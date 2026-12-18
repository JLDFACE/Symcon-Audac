<?php

/*
 * Audac NWP (NWP220/NWP222 Dante-Wandpanel) - IP-Symcon Modul
 *
 * Steuerung per ASCII ueber UDP Port 8711 (das Panel hat keinen offenen TCP-Port).
 * Parent = UDP Socket, wird automatisch auf Host:8711 eingestellt.
 *
 * Format (Command Manual NWP220 V1.4.1):
 *   #|NWP220>1||GET_REQ^ALL_IN^VOLUME||U|\r\n
 *   #||NWP220>1|GET_RSP^ALL_IN^VOLUME|0.00^0.00^...|<CRC32>|
 * SET_REQ wird mit GET_RSP beantwortet, wenn der Wert gueltig war.
 *
 * Eingangs-Index (wie ALL_IN und ROUTE): 1/2 XLR, 5/6 Bluetooth L/R, 9-12 Dante In 1-4.
 * Ausgaenge: Dante Out 1-4 (ALL_OUT).
 *
 * Live verifiziert am 14.12.2026 an einem NWP220 (192.168.2.148): GET_REQ ALL_IN/ALL_OUT.
 *
 * Bluetooth-Rueckmeldung (verbundenes Geraet) gibt es NUR im binaeren Audac-Touch-Protokoll
 * (gleicher UDP-Port 8711, reverse-engineered per Mitschnitt 14.12.2026):
 *   Anfrage: 02 00000000 | c007 0200 0100 | 020c 0100 0100 | 28 01 <seq> | 4b1e 0000 1f43 0005 0001 0001 01
 *   Antwort: ... 41 <seq> | 4b1e 0000 1f43 <len> | 0001 <n> <Name\0> | 0002 0006 <MAC>
 *   4b1e = verbundenes Geraet (Index 0/1 = Bluetooth L/R), 4b1f = bekannte Geraete (Index 0..9).
 *   Getrennt: Name "\n", MAC 00:00:00:00:00:00. Typ 2717 (Zahl) liefert Fehler 0x0194.
 *   Das Panel meldet Aenderungen zusaetzlich per Multicast 239.254.222.222:8712 (hier nicht genutzt).
 *
 * Synchronitaet: Set-Funktionen schreiben den Wert sofort in die Variable (auch bei Aufruf aus
 * Skripten), halten Antworten fuer diesen Wert bis zum Zuruecklesen zurueck und fragen 0,5 s
 * nach der letzten Aenderung ALL_IN/ALL_OUT fuer den betroffenen Wert ab (Timer ReadBack).
 *
 * SymBox-/Catan-sicher: kein strict_types, keine PHP8-Typen.
 */

class AudacNWP extends IPSModule
{
    const UDP_SOCKET = '{82347F20-F541-41E1-AC5B-A636FD3AE2D8}';
    const TX_DATA    = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
    const PORT       = 8711;

    // Index => array(Target, Name)
    private static $inputs = array(
        1  => array('INPUT_XLR>1', 'XLR 1'),
        2  => array('INPUT_XLR>2', 'XLR 2'),
        5  => array('INPUT_BLUETOOTH>1', 'Bluetooth L'),
        6  => array('INPUT_BLUETOOTH>2', 'Bluetooth R'),
        9  => array('INPUT_DANTE>1', 'Dante In 1'),
        10 => array('INPUT_DANTE>2', 'Dante In 2'),
        11 => array('INPUT_DANTE>3', 'Dante In 3'),
        12 => array('INPUT_DANTE>4', 'Dante In 4')
    );

    public function Create()
    {
        parent::Create();

        $this->RequireParent(self::UDP_SOCKET);

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Device', 'NWP220');
        $this->RegisterPropertyInteger('Address', 1);
        $this->RegisterPropertyInteger('PollInterval', 10);
        $this->RegisterPropertyBoolean('ShowDanteInputs', false);

        $this->SetBuffer('Rx', '');
        $this->SetBuffer('LastRx', '0');

        $this->RegisterTimer('Poll', 0, 'ANWP_Refresh($_IPS[\'TARGET\']);');
        $this->RegisterTimer('BtPoll', 0, 'ANWP_RefreshBluetooth($_IPS[\'TARGET\']);');
        $this->SetBuffer('Seq', '0');
        $this->RegisterTimer('ReadBack', 0, 'ANWP_ReadBack($_IPS[\'TARGET\']);');
        $this->SetBuffer('Pending', '{}');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->SyncProfiles();
        $this->SyncVariables();
        $this->SetBuffer('Rx', '');
        $this->SetBuffer('Pending', '{}');
        $this->SetTimerInterval('ReadBack', 0);

        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->ConfigureParent();
        }

        if (trim($this->ReadPropertyString('Host')) === '') {
            $this->SetTimerInterval('Poll', 0);
            $this->SetTimerInterval('BtPoll', 0);
            $this->SetStatus(104);
            return;
        }
        $this->SetStatus(102);
        $this->SetTimerInterval('Poll', max(5, $this->ReadPropertyInteger('PollInterval')) * 1000);
        $this->SetTimerInterval('BtPoll', 5000);
        if (IPS_GetKernelRunlevel() == KR_READY) {
            $this->Refresh();
            $this->RefreshBluetooth();
        }
    }

    public function Destroy()
    {
        $prefix = 'ANWP.' . $this->InstanceID . '.';
        foreach (IPS_GetVariableProfileList() as $p) {
            if (strpos($p, $prefix) === 0) {
                @IPS_DeleteVariableProfile($p);
            }
        }
        parent::Destroy();
    }

    // ---------- oeffentliche Funktionen ----------

    public function Refresh()
    {
        // Online = Antwort in den letzten 3 Abfrage-Intervallen
        $last = (int)$this->GetBuffer('LastRx');
        $limit = max(30, 3 * max(5, $this->ReadPropertyInteger('PollInterval')));
        $this->SetValueIfChanged('Online', $last > 0 && (time() - $last) <= $limit);

        // Das Panel verliert Antworten, wenn mehrere Abfragen direkt hintereinander kommen
        // (live gesehen) -> kurze Pause zwischen den Abfragen.
        $queries = array(
            array('ALL_IN', 'VOLUME'), array('ALL_IN', 'MUTE'),
            array('ALL_OUT', 'VOLUME'), array('ALL_OUT', 'MUTE'), array('ALL_OUT', 'ROUTE')
        );
        foreach ($queries as $i => $q) {
            if ($i > 0) {
                IPS_Sleep(150);
            }
            $this->Send('GET_REQ', $q[0], $q[1], '');
        }
    }

    public function SetInputVolume(int $Input, int $Volume)
    {
        $t = $this->InputTarget($Input);
        $v = $this->Clamp($Volume, -90, 0);
        if ($this->Send('SET_FRC', $t . '>VOLUME>1', 'VOLUME', (string)$v)) {
            $this->Changed('InVol' . $Input, $v);
        }
    }

    public function SetInputMute(int $Input, bool $Mute)
    {
        $t = $this->InputTarget($Input);
        if ($this->Send('SET_REQ', $t . '>VOLUME>1', 'MUTE', $Mute ? 'TRUE' : 'FALSE')) {
            $this->Changed('InMute' . $Input, $Mute);
        }
    }

    public function SetOutputVolume(int $Output, int $Volume)
    {
        $o = $this->OutputNo($Output);
        $v = $this->Clamp($Volume, -90, 0);
        if ($this->Send('SET_FRC', 'OUTPUT_DANTE>' . $o . '>VOLUME>1', 'VOLUME', (string)$v)) {
            $this->Changed('OutVol' . $o, $v);
        }
    }

    public function SetOutputMute(int $Output, bool $Mute)
    {
        $o = $this->OutputNo($Output);
        if ($this->Send('SET_REQ', 'OUTPUT_DANTE>' . $o . '>VOLUME>1', 'MUTE', $Mute ? 'TRUE' : 'FALSE')) {
            $this->Changed('OutMute' . $o, $Mute);
        }
    }

    public function SetOutputRoute(int $Output, int $Input)
    {
        if ($Input < 0 || $Input > 21) {
            // -1 = "Gemischt" kann man nur lesen, nicht setzen
            trigger_error('Eingang ' . $Input . ' ungueltig (0 = aus, 1-21)', E_USER_WARNING);
            return;
        }
        $o = $this->OutputNo($Output);
        if ($this->Send('SET_REQ', 'OUTPUT_DANTE>' . $o . '>MIXER>1', 'ROUTE', (string)$Input)) {
            $this->Changed('OutRoute' . $o, $Input);
        }
    }

    // Timer: geaenderte Werte nach dem Setzen zuruecklesen (je Wertart eine ALL_IN/ALL_OUT-Abfrage)
    public function ReadBack()
    {
        $this->SetTimerInterval('ReadBack', 0);
        $queries = array();
        foreach ($this->TakePending() as $ident) {
            $q = $this->QueryFor($ident);
            if ($q !== null) {
                $queries[implode('^', $q)] = $q;
            }
        }
        $i = 0;
        foreach ($queries as $q) {
            if ($i++ > 0) {
                IPS_Sleep(150);
            }
            $this->Send('GET_REQ', $q[0], $q[1], '');
        }
    }

    public function RefreshBluetooth()
    {
        // binaere Anfrage wie Audac Touch: verbundenes Geraet (Param 4b1e, Index 0 = Bluetooth L)
        $seq = ((int)$this->GetBuffer('Seq') + 1) % 256;
        $this->SetBuffer('Seq', (string)$seq);
        $frame = hex2bin('0200000000c00702000100020c010001002801' . sprintf('%02x', $seq) . '4b1e00001f4300050001000101');
        $this->SendRawBytes($frame);
    }

    public function BluetoothPair()
    {
        $this->Send('SET_REQ', 'INPUT_BLUETOOTH>1>BLUETOOTH>1', 'BT_PAIR', 'TRUE');
    }

    public function BluetoothDisconnect()
    {
        $this->Send('SET_REQ', 'INPUT_BLUETOOTH>1>BLUETOOTH>1', 'BT_DISCONNECT', 'TRUE');
    }

    public function SendRaw(string $Command)
    {
        $this->SendLine($Command);
    }

    public function RequestAction($Ident, $Value)
    {
        if (preg_match('/^InVol(\d+)$/', $Ident, $m)) {
            $this->SetInputVolume((int)$m[1], (int)$Value);
        } elseif (preg_match('/^InMute(\d+)$/', $Ident, $m)) {
            $this->SetInputMute((int)$m[1], (bool)$Value);
        } elseif (preg_match('/^OutVol(\d+)$/', $Ident, $m)) {
            $this->SetOutputVolume((int)$m[1], (int)$Value);
        } elseif (preg_match('/^OutMute(\d+)$/', $Ident, $m)) {
            $this->SetOutputMute((int)$m[1], (bool)$Value);
        } elseif (preg_match('/^OutRoute(\d+)$/', $Ident, $m)) {
            $this->SetOutputRoute((int)$m[1], (int)$Value);
        } elseif ($Ident === 'Bluetooth') {
            if ((int)$Value === 1) {
                $this->BluetoothPair();
            } elseif ((int)$Value === 2) {
                $this->BluetoothDisconnect();
            }
            return; // Taster, kein Zustand
        } else {
            throw new Exception('Unbekannte Variable ' . $Ident);
        }
        // Wert setzen die Set-Funktionen selbst (auch bei Aufruf aus Skripten)
    }

    public function ReceiveData($JSONString)
    {
        $data = json_decode($JSONString, true);
        if (!is_array($data) || !isset($data['Buffer'])) {
            return '';
        }
        $raw = $this->DecodeBuffer((string)$data['Buffer']);
        if ($raw !== '' && $raw[0] === "\x02") {
            $this->HandleBinary($raw); // ein UDP-Datagramm = ein Binaer-Telegramm
            return '';
        }
        $buf = $this->GetBuffer('Rx') . $raw;
        // UDP-Datagramme enden nicht immer mit Zeilenende -> an '#' und CR/LF trennen
        $buf = str_replace("\r", "\n", $buf);
        $parts = explode("\n", $buf);
        $rest = array_pop($parts);
        // ein vollstaendiges Telegramm endet mit "|" (CRC-Feld + "|")
        if ($rest !== '' && substr($rest, -1) === '|' && substr_count($rest, '|') >= 6) {
            $parts[] = $rest;
            $rest = '';
        }
        if (strlen($rest) > 4096) {
            $rest = '';
        }
        $this->SetBuffer('Rx', $rest);

        foreach ($parts as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $this->SendDebug('Rx', $line, 0);
            $this->HandleLine($line);
        }
        return '';
    }

    public function GetConfigurationForm()
    {
        return file_get_contents(__DIR__ . '/form.json');
    }

    // ---------- Protokoll ----------

    private function Send($type, $target, $command, $args)
    {
        $dest = $this->ReadPropertyString('Device') . '>' . $this->ReadPropertyInteger('Address');
        return $this->SendLine('#|' . $dest . '||' . $type . '^' . $target . '^' . $command . '|' . $args . '|U|');
    }

    private function SendLine($line)
    {
        if (trim($this->ReadPropertyString('Host')) === '') {
            return false;
        }
        if (!$this->HasActiveParent()) {
            $this->SendDebug('Tx (kein aktiver Parent)', $line, 0);
            return false;
        }
        $this->SendDebug('Tx', $line, 0);
        $this->SendDataToParent(json_encode(array(
            'DataID' => self::TX_DATA,
            'Buffer' => $this->EncodeBuffer($line . "\r\n")
        )));
        return true;
    }

    // Wert sofort uebernehmen, Antworten fuer diesen Wert bis zum Zuruecklesen zurueckhalten
    private function Changed($ident, $value)
    {
        $this->SetValueIfChanged($ident, $value);
        $this->LockPending();
        $p = json_decode($this->GetBuffer('Pending'), true);
        if (!is_array($p)) {
            $p = array();
        }
        $p[$ident] = true;
        $this->SetBuffer('Pending', json_encode($p));
        $this->UnlockPending();
        $this->SetTimerInterval('ReadBack', 500);
    }

    private function TakePending()
    {
        $this->LockPending();
        $p = json_decode($this->GetBuffer('Pending'), true);
        $this->SetBuffer('Pending', '{}');
        $this->UnlockPending();
        return is_array($p) ? array_keys($p) : array();
    }

    private function IsPending($ident)
    {
        $p = json_decode($this->GetBuffer('Pending'), true);
        return is_array($p) && isset($p[$ident]);
    }

    private function LockPending()
    {
        IPS_SemaphoreEnter('ANWP.' . $this->InstanceID . '.Pending', 1000);
    }

    private function UnlockPending()
    {
        IPS_SemaphoreLeave('ANWP.' . $this->InstanceID . '.Pending');
    }

    private function QueryFor($ident)
    {
        $map = array(
            'InVol' => array('ALL_IN', 'VOLUME'), 'InMute' => array('ALL_IN', 'MUTE'),
            'OutVol' => array('ALL_OUT', 'VOLUME'), 'OutMute' => array('ALL_OUT', 'MUTE'),
            'OutRoute' => array('ALL_OUT', 'ROUTE')
        );
        if (preg_match('/^([A-Za-z]+)\d+$/', $ident, $m) && isset($map[$m[1]])) {
            return $map[$m[1]];
        }
        return null;
    }

    private function SendRawBytes($bytes)
    {
        if (trim($this->ReadPropertyString('Host')) === '' || !$this->HasActiveParent()) {
            return;
        }
        $this->SendDebug('Tx bin', bin2hex($bytes), 0);
        $this->SendDataToParent(json_encode(array('DataID' => self::TX_DATA, 'Buffer' => $this->EncodeBuffer($bytes))));
    }

    private function HandleBinary($d)
    {
        $this->SendDebug('Rx bin', bin2hex($d), 0);
        // Kopf: 5 + 6 + 6 Byte Adressen, dann Typ (41 = Antwort, c0 = Meldung) und Sequenz
        if (strlen($d) < 21) {
            return;
        }
        $pos = 20; // erstes Item nach Kopf (17) + Typ/Flag/Seq (3)
        while ($pos + 8 <= strlen($d)) {
            $param = bin2hex(substr($d, $pos, 2));
            $idx = unpack('n', substr($d, $pos + 2, 2))[1];
            $type = bin2hex(substr($d, $pos + 4, 2));
            $len = unpack('n', substr($d, $pos + 6, 2))[1];
            $payload = substr($d, $pos + 8, $len);
            $pos += 8 + $len;
            if ($param === '4b1e' && $type === '1f43' && $idx === 0) {
                $f = $this->ParseFields($payload);
                $name = isset($f[1]) ? trim(rtrim($f[1], "\0")) : '';
                $mac = isset($f[2]) && strlen($f[2]) === 6 ? strtoupper(implode(':', str_split(bin2hex($f[2]), 2))) : '';
                $connected = $mac !== '' && $mac !== '00:00:00:00:00:00';
                $this->SetBuffer('LastRx', (string)time());
                $this->SetValueIfChanged('BtConnected', $connected);
                $this->SetValueIfChanged('BtDevice', $connected ? $name : '');
                $this->SetValueIfChanged('BtMac', $connected ? $mac : '');
            }
        }
    }

    private function ParseFields($p)
    {
        // Folge von Tag(2) Laenge(2) Wert
        $out = array();
        $i = 0;
        while ($i + 4 <= strlen($p)) {
            $tag = unpack('n', substr($p, $i, 2))[1];
            $len = unpack('n', substr($p, $i + 2, 2))[1];
            $out[$tag] = substr($p, $i + 4, $len);
            $i += 4 + $len;
        }
        return $out;
    }

    private function HandleLine($line)
    {
        // #|Dest|Source|Type^Target^Command|Args|CRC|
        $f = explode('|', $line);
        if (count($f) < 6 || $f[0] !== '#') {
            return;
        }
        $tc = explode('^', $f[3]);
        if (count($tc) < 3 || $tc[0] !== 'GET_RSP') {
            return;
        }
        $this->SetBuffer('LastRx', (string)time());
        $this->SetValueIfChanged('Online', true);

        $target = $tc[1];
        $cmd = $tc[2];
        $args = $f[4];

        if ($target === 'ALL_IN' || $target === 'ALL_OUT') {
            $vals = explode('^', $args);
            foreach ($vals as $i => $v) {
                if ($v === '') {
                    continue;
                }
                $idx = $i + 1;
                if ($target === 'ALL_IN') {
                    if (!isset(self::$inputs[$idx])) {
                        continue;
                    }
                    $this->Apply('In', $idx, $cmd, $v);
                } elseif ($idx <= 4) {
                    $this->Apply('Out', $idx, $cmd, $v);
                }
            }
            return;
        }

        // Einzel-Target, z. B. INPUT_XLR>1>VOLUME>1 oder OUTPUT_DANTE>2>MIXER>1
        $t = explode('>', $target);
        if (count($t) < 2) {
            return;
        }
        $base = $t[0] . '>' . $t[1];
        if ($t[0] === 'OUTPUT_DANTE') {
            $this->Apply('Out', (int)$t[1], $cmd, $args);
            return;
        }
        foreach (self::$inputs as $idx => $in) {
            if ($in[0] === $base) {
                $this->Apply('In', $idx, $cmd, $args);
                return;
            }
        }
    }

    private function Apply($side, $idx, $cmd, $v)
    {
        switch ($cmd) {
            case 'VOLUME':
                $ident = $side . 'Vol' . $idx;
                $value = (int)round((float)$v);
                break;
            case 'MUTE':
                $ident = $side . 'Mute' . $idx;
                $value = (strtoupper($v) === 'TRUE');
                break;
            case 'ROUTE':
                if ($side !== 'Out') {
                    return;
                }
                $ident = 'OutRoute' . $idx;
                $value = (int)$v;
                break;
            default:
                return;
        }
        if ($this->IsPending($ident)) {
            $this->SendDebug('Rx verworfen', $ident . ' = ' . json_encode($value) . ' (Wert gerade gesetzt)', 0);
            return;
        }
        if (@$this->GetIDForIdent($ident)) {
            $this->SetValueIfChanged($ident, $value);
        }
    }

    // ---------- Parent ----------

    private function ConfigureParent()
    {
        $inst = IPS_GetInstance($this->InstanceID);
        $parent = $inst['ConnectionID'];
        if ($parent <= 0 || !IPS_InstanceExists($parent)) {
            return;
        }
        $pi = IPS_GetInstance($parent);
        if ($pi['ModuleInfo']['ModuleID'] !== self::UDP_SOCKET) {
            return; // fremder Parent: nicht anfassen
        }
        $host = trim($this->ReadPropertyString('Host'));
        $changed = false;
        if (IPS_GetProperty($parent, 'Host') !== $host) {
            IPS_SetProperty($parent, 'Host', $host);
            $changed = true;
        }
        if ((int)IPS_GetProperty($parent, 'Port') !== self::PORT) {
            IPS_SetProperty($parent, 'Port', self::PORT);
            $changed = true;
        }
        if ((bool)IPS_GetProperty($parent, 'Open') !== ($host !== '')) {
            IPS_SetProperty($parent, 'Open', $host !== '');
            $changed = true;
        }
        if ($changed) {
            @IPS_ApplyChanges($parent);
        }
        if (in_array(IPS_GetName($parent), array('', 'UDP Socket'), true) && $host !== '') {
            IPS_SetName($parent, 'Audac NWP UDP ' . $host);
        }
    }

    // ---------- Variablen ----------

    private function SyncProfiles()
    {
        $p = 'ANWP.' . $this->InstanceID . '.';
        $this->EnsureIntegerProfile($p . 'Volume', 'Intensity', ' dB', -90, 0, 1, array());
        $assoc = array(array(-1, 'Gemischt', ''), array(0, 'Aus', ''));
        foreach (self::$inputs as $idx => $in) {
            $assoc[] = array($idx, $in[1], '');
        }
        $this->EnsureIntegerProfile($p . 'Route', 'Shuffle', '', -1, 21, 1, $assoc);
        if (!IPS_VariableProfileExists($p . 'BtConnected')) {
            IPS_CreateVariableProfile($p . 'BtConnected', VARIABLETYPE_BOOLEAN);
        }
        IPS_SetVariableProfileIcon($p . 'BtConnected', 'Bluetooth');
        IPS_SetVariableProfileAssociation($p . 'BtConnected', 0, 'getrennt', '', -1);
        IPS_SetVariableProfileAssociation($p . 'BtConnected', 1, 'verbunden', '', -1);
        $this->EnsureIntegerProfile($p . 'Bluetooth', 'Bluetooth', '', 0, 2, 1, array(
            array(1, 'Koppeln', ''),
            array(2, 'Trennen', '')
        ));
    }

    private function SyncVariables()
    {
        $p = 'ANWP.' . $this->InstanceID . '.';
        $dante = $this->ReadPropertyBoolean('ShowDanteInputs');

        $this->RegisterVariableBoolean('Online', 'Online', '~Alert.Reversed', 1);

        $pos = 10;
        foreach (self::$inputs as $idx => $in) {
            $keep = ($idx < 9) || $dante;
            $this->MaintainVariable('InVol' . $idx, $in[1] . ' Lautstärke', VARIABLETYPE_INTEGER, $p . 'Volume', $pos, $keep);
            $this->MaintainVariable('InMute' . $idx, $in[1] . ' Stumm', VARIABLETYPE_BOOLEAN, '~Switch', $pos + 1, $keep);
            if ($keep) {
                $this->EnableAction('InVol' . $idx);
                $this->EnableAction('InMute' . $idx);
            }
            $pos += 2;
        }

        $pos = 50;
        for ($o = 1; $o <= 4; $o++) {
            $this->MaintainVariable('OutRoute' . $o, 'Dante Out ' . $o . ' Quelle', VARIABLETYPE_INTEGER, $p . 'Route', $pos, true);
            $this->MaintainVariable('OutVol' . $o, 'Dante Out ' . $o . ' Lautstärke', VARIABLETYPE_INTEGER, $p . 'Volume', $pos + 1, true);
            $this->MaintainVariable('OutMute' . $o, 'Dante Out ' . $o . ' Stumm', VARIABLETYPE_BOOLEAN, '~Switch', $pos + 2, true);
            $this->EnableAction('OutRoute' . $o);
            $this->EnableAction('OutVol' . $o);
            $this->EnableAction('OutMute' . $o);
            $pos += 3;
        }

        $this->RegisterVariableInteger('Bluetooth', 'Bluetooth', $p . 'Bluetooth', 70);
        $this->EnableAction('Bluetooth');
        $this->RegisterVariableBoolean('BtConnected', 'Bluetooth verbunden', $p . 'BtConnected', 71);
        $this->RegisterVariableString('BtDevice', 'Bluetooth-Gerät', '', 72);
        $this->RegisterVariableString('BtMac', 'Bluetooth-MAC', '', 73);
    }

    // ---------- Hilfen ----------

    private function InputTarget($input)
    {
        if (!isset(self::$inputs[$input])) {
            throw new Exception('Eingang ' . $input . ' gibt es nicht (1, 2, 5, 6, 9-12)');
        }
        return self::$inputs[$input][0];
    }

    private function OutputNo($output)
    {
        if ($output < 1 || $output > 4) {
            throw new Exception('Ausgang ' . $output . ' gibt es nicht (1-4)');
        }
        return $output;
    }

    private function Clamp($v, $min, $max)
    {
        return max($min, min($max, (int)$v));
    }

    private function EnsureIntegerProfile($name, $icon, $suffix, $min, $max, $step, $assoc)
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, '', $suffix);
        IPS_SetVariableProfileValues($name, $min, $max, $step);
        $old = IPS_GetVariableProfile($name)['Associations'];
        foreach ($old as $a) {
            IPS_SetVariableProfileAssociation($name, $a['Value'], '', '', -1);
        }
        foreach ($assoc as $a) {
            IPS_SetVariableProfileAssociation($name, $a[0], $a[1], $a[2], -1);
        }
    }

    private function SetValueIfChanged($ident, $value)
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id && GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function EncodeBuffer($s)
    {
        if (function_exists('mb_convert_encoding')) {
            return mb_convert_encoding($s, 'UTF-8', 'ISO-8859-1');
        }
        return utf8_encode($s);
    }

    private function DecodeBuffer($s)
    {
        if (function_exists('mb_convert_encoding')) {
            $d = @mb_convert_encoding($s, 'ISO-8859-1', 'UTF-8');
            if (is_string($d)) {
                return $d;
            }
        }
        return @utf8_decode($s);
    }
}
