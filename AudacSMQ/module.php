<?php

/*
 * Audac SMQ / SMA / PMQ Endstufen - IP-Symcon Modul
 *
 * Zwei Wege, gleiches ASCII-Protokoll:
 *   1. Netzwerk ueber die Dante-Karte ANI44XT: UDP Port 8711 (so macht es Audac Touch).
 *      Die Endstufe antwortet IMMER an Port 8711 des Absenders, nicht an dessen
 *      Absender-Port -> der UDP Socket muss auf Port 8711 gebunden sein. Mehrere Endstufen
 *      teilen sich deshalb EINEN UDP Socket; gesendet wird mit Ziel-IP je Instanz, Antworten
 *      werden ueber die Absender-IP zugeordnet.
 *      Live verifiziert am 14.12.2026 an einer SMQ350 (192.168.2.147) vom Catan C1 aus.
 *   2. RS-232 (19200 Baud, 8N1): Parent Serial Port oder Client Socket zu einem Wandler.
 *
 * Format (SMA, SMQ & PMQ Commands manual V1.1, plus Mitschnitt Audac Touch):
 *   #|Q001|SYMC|GV01|0|U|\r\n          Lautstaerke Ausgang 1 lesen
 *   #|SYMC|Q001|V01|0|e55a|\r\n        Antwort (0 = 0 dB)
 *   #|Q001|SYMC|SV01|30|U|\r\n         Ausgang 1 auf -30 dB -> Quittung SV01|+
 *   #|SYMC|Q001|R01|0^7|034d|\r\n      Routing: zweiter Wert = Eingang (erster unbekannt)
 *   #|SYMC|Q001|TE|29^29^29^29|...     Temperaturen
 *   #|SYMC|Q001|PW|SMQ^user^0000^0000  Antwort auf GPW (Modell u. a.)
 * Adresse laut Handbuch "fest Q001" - in der Praxis nicht: SMQ1250 = Q002 (Mitschnitt
 * Audac Touch 14.12.2026). Daher Property Address (Standard Q001). Pruefsumme: CRC-16/ARC ueber alles nach '#' bis einschliesslich
 * des letzten '|'; 'U' wird ebenfalls akzeptiert (live geprueft). Wir senden CRC.
 * Lautstaerke als positive Daempfung 0 (max) .. 70 (min) - hier als 0 .. -70 dB.
 * Routing 0 = kein Eingang, 1/2 = In 1/2, 3 = In 1+2, 4/5 = In 3/4, 6 = In 3+4,
 *         7-12 = Dante (7/8 = Dante 1/2, 9 = 1+2, 10/11 = 3/4, 12 = 3+4).
 *
 * Synchronitaet: Die Endstufe quittiert Set-Befehle nur mit "+" (ohne Wert). Deshalb schreibt
 * jede Set-Funktion den Wert sofort in die Variable (auch bei Aufruf aus Skripten), haelt fuer
 * diesen Wert eintreffende Abfrage-Antworten zurueck (sonst springt er kurz auf den alten Stand)
 * und liest ihn 0,5 s nach der letzten Aenderung gezielt zurueck (Timer ReadBack).
 *
 * SymBox-/Catan-sicher: kein strict_types, keine PHP8-Typen.
 */

class AudacSMQ extends IPSModule
{
    const SERIAL_PORT = '{6DC3D946-0D31-450F-A8C6-C42DB8D7D4F1}';
    const UDP_SOCKET  = '{82347F20-F541-41E1-AC5B-A636FD3AE2D8}';
    const TX_DATA     = '{79827379-F36E-4ADA-8A95-5F8D1DC92FA9}';
    const TX_UDP      = '{8E4D9B23-E0F2-1E05-41D8-C21EA53B8706}';
    const SOURCE      = 'SYMC';
    const PORT        = 8711;

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Address', 'Q001');
        $this->RegisterPropertyInteger('Channels', 4);
        $this->RegisterPropertyInteger('PollInterval', 10);
        $this->RegisterPropertyBoolean('ShowTemperature', true);

        $this->SetBuffer('Rx', '');
        $this->SetBuffer('LastRx', '0');

        $this->RegisterTimer('Poll', 0, 'ASMQ_Refresh($_IPS[\'TARGET\']);');
        $this->RegisterTimer('ReadBack', 0, 'ASMQ_ReadBack($_IPS[\'TARGET\']);');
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

        $this->SetTimerInterval('Poll', max(5, $this->ReadPropertyInteger('PollInterval')) * 1000);
        $this->UpdateStatus();
        if (IPS_GetKernelRunlevel() == KR_READY && $this->Ready()) {
            $this->Refresh();
        }
    }

    public function Destroy()
    {
        $prefix = 'ASMQ.' . $this->InstanceID . '.';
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
        $last = (int)$this->GetBuffer('LastRx');
        $limit = max(30, 3 * max(5, $this->ReadPropertyInteger('PollInterval')));
        $this->SetValueIfChanged('Online', $last > 0 && (time() - $last) <= $limit);
        $this->UpdateStatus();
        if (!$this->Ready()) {
            return;
        }

        $cmds = array();
        for ($o = 1; $o <= $this->Channels(); $o++) {
            $cmds[] = 'GV' . $this->Two($o);
            $cmds[] = 'GR' . $this->Two($o);
            $cmds[] = 'GM' . $this->Two($o);
        }
        if ($this->ReadPropertyBoolean('ShowTemperature')) {
            $cmds[] = 'GTE';
        }
        foreach ($cmds as $i => $c) {
            if ($i > 0) {
                IPS_Sleep(60);
            }
            $this->Send($c, '0');
        }
    }

    public function SetVolume(int $Output, int $Volume)
    {
        $o = $this->OutputNo($Output);
        $att = max(0, min(70, -(int)$Volume)); // -30 dB -> 30
        if ($this->Send('SV' . $this->Two($o), (string)$att)) {
            $this->Changed('V', $o, -$att);
        }
    }

    public function VolumeUp(int $Output)
    {
        $o = $this->OutputNo($Output);
        if ($this->Send('SVU' . $this->Two($o), '0')) {
            $this->Changed('V', $o, null);
        }
    }

    public function VolumeDown(int $Output)
    {
        $o = $this->OutputNo($Output);
        if ($this->Send('SVD' . $this->Two($o), '0')) {
            $this->Changed('V', $o, null);
        }
    }

    public function SetMute(int $Output, bool $Mute)
    {
        $o = $this->OutputNo($Output);
        if ($this->Send('SM' . $this->Two($o), $Mute ? '1' : '0')) {
            $this->Changed('M', $o, $Mute);
        }
    }

    public function SetRouting(int $Output, int $Input)
    {
        if ($Input < 0 || $Input > 12) {
            trigger_error('Eingang ' . $Input . ' ungueltig (0-12)', E_USER_WARNING);
            return;
        }
        $o = $this->OutputNo($Output);
        if ($this->Send('SR' . $this->Two($o), (string)$Input)) {
            $this->Changed('R', $o, $Input);
        }
    }

    // Timer: geaenderte Werte nach dem Setzen gezielt zuruecklesen
    public function ReadBack()
    {
        $this->SetTimerInterval('ReadBack', 0);
        $keys = $this->TakePending();
        foreach ($keys as $i => $k) {
            if ($i > 0) {
                IPS_Sleep(60);
            }
            $this->Send('G' . $k, '0');
        }
    }

    public function SendRaw(string $Command)
    {
        $this->SendLine($Command);
    }

    public function RequestAction($Ident, $Value)
    {
        if (preg_match('/^Volume(\d)$/', $Ident, $m)) {
            $this->SetVolume((int)$m[1], (int)$Value);
        } elseif (preg_match('/^Mute(\d)$/', $Ident, $m)) {
            $this->SetMute((int)$m[1], (bool)$Value);
        } elseif (preg_match('/^Route(\d)$/', $Ident, $m)) {
            $this->SetRouting((int)$m[1], (int)$Value);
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
        // Geteilter UDP Socket: nur Antworten der eigenen Endstufe
        // (am UDP Socket kommen Daten u. U. doppelt: einfach und erweitert mit ClientIP -
        //  nur die erweiterte Variante auswerten)
        if ($this->IsUdp()) {
            if (!isset($data['ClientIP']) || $data['ClientIP'] !== trim($this->ReadPropertyString('Host'))) {
                return '';
            }
        }
        $buf = $this->GetBuffer('Rx') . $this->DecodeBuffer((string)$data['Buffer']);
        $buf = str_replace("\r", "\n", $buf);
        $parts = explode("\n", $buf);
        $rest = array_pop($parts);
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

    private function Send($command, $arg)
    {
        $body = '|' . $this->Address() . '|' . self::SOURCE . '|' . $command . '|' . $arg . '|';
        return $this->SendLine('#' . $body . sprintf('%04x', $this->Crc16Arc($body)) . '|');
    }

    private function SendLine($line)
    {
        if (!$this->Ready()) {
            $this->SendDebug('Tx (nicht bereit)', $line, 0);
            return false;
        }
        $this->SendDebug('Tx', $line, 0);
        $buffer = $this->EncodeBuffer($line . "\r\n");
        if ($this->IsUdp()) {
            $this->SendDataToParent(json_encode(array(
                'DataID'     => self::TX_UDP,
                'Buffer'     => $buffer,
                'ClientIP'   => trim($this->ReadPropertyString('Host')),
                'ClientPort' => self::PORT,
                'Broadcast'  => false
            )));
        } else {
            $this->SendDataToParent(json_encode(array('DataID' => self::TX_DATA, 'Buffer' => $buffer)));
        }
        return true;
    }

    // Wert sofort uebernehmen, Abfrage-Antworten bis zum Zuruecklesen zurueckhalten
    private function Changed($kind, $output, $value)
    {
        $idents = array('V' => 'Volume', 'M' => 'Mute', 'R' => 'Route');
        if ($value !== null) {
            $this->SetIfExists($idents[$kind] . $output, $value);
        }
        $this->LockPending();
        $p = json_decode($this->GetBuffer('Pending'), true);
        if (!is_array($p)) {
            $p = array();
        }
        $p[$kind . $this->Two($output)] = true;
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

    private function IsPending($key)
    {
        $p = json_decode($this->GetBuffer('Pending'), true);
        return is_array($p) && isset($p[$key]);
    }

    private function LockPending()
    {
        IPS_SemaphoreEnter('ASMQ.' . $this->InstanceID . '.Pending', 1000);
    }

    private function UnlockPending()
    {
        IPS_SemaphoreLeave('ASMQ.' . $this->InstanceID . '.Pending');
    }

    private function HandleLine($line)
    {
        // #|Dest|Source|Command|Arg|CRC|
        $p = strpos($line, '#');
        if ($p === false) {
            return;
        }
        $f = explode('|', substr($line, $p));
        if (count($f) < 6 || $f[2] !== $this->Address()) {
            return;
        }
        $cmd = $f[3];
        $arg = $f[4];
        $this->SetBuffer('LastRx', (string)time());
        $this->SetValueIfChanged('Online', true);
        if ($arg === '+') {
            return; // Quittung
        }

        // Wert gerade gesetzt und noch nicht zurueckgelesen: aeltere Abfrage-Antwort verwerfen
        if (preg_match('/^([VMR])0?(\d)$/', $cmd, $m) && $this->IsPending($m[1] . $this->Two((int)$m[2]))) {
            $this->SendDebug('Rx verworfen', $line . ' (Wert gerade gesetzt)', 0);
            return;
        }

        if (preg_match('/^V0?(\d)$/', $cmd, $m)) {
            $this->SetIfExists('Volume' . $m[1], -(int)$arg);
        } elseif (preg_match('/^R0?(\d)$/', $cmd, $m)) {
            $v = explode('^', $arg);
            $this->SetIfExists('Route' . $m[1], (int)end($v));
        } elseif (preg_match('/^M0?(\d)$/', $cmd, $m)) {
            $this->SetIfExists('Mute' . $m[1], ((int)$arg) === 1);
        } elseif ($cmd === 'TE') {
            foreach (explode('^', $arg) as $i => $t) {
                if ($t !== '') {
                    $this->SetIfExists('Temp' . ($i + 1), (float)$t);
                }
            }
        }
    }

    private function Crc16Arc($s)
    {
        $c = 0;
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c ^= ord($s[$i]);
            for ($k = 0; $k < 8; $k++) {
                $c = ($c & 1) ? (($c >> 1) ^ 0xA001) : ($c >> 1);
            }
        }
        return $c & 0xFFFF;
    }

    // ---------- Parent ----------

    private function ParentID()
    {
        $p = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        return ($p > 0 && IPS_InstanceExists($p)) ? $p : 0;
    }

    private function IsUdp()
    {
        $p = $this->ParentID();
        return $p && IPS_GetInstance($p)['ModuleInfo']['ModuleID'] === self::UDP_SOCKET;
    }

    private function Ready()
    {
        if (!$this->HasActiveParent()) {
            return false;
        }
        return !$this->IsUdp() || trim($this->ReadPropertyString('Host')) !== '';
    }

    private function UpdateStatus()
    {
        if ($this->IsUdp() && trim($this->ReadPropertyString('Host')) === '') {
            $this->SetStatus(201);
        } else {
            $this->SetStatus($this->HasActiveParent() ? 102 : 104);
        }
    }

    private function ConfigureParent()
    {
        $parent = $this->ParentID();
        if (!$parent) {
            return;
        }
        $module = IPS_GetInstance($parent)['ModuleInfo']['ModuleID'];
        $want = array();
        if ($module === self::SERIAL_PORT) {
            $want = array('BaudRate' => '19200', 'DataBits' => '8', 'StopBits' => '1', 'Parity' => 'None');
        } elseif ($module === self::UDP_SOCKET) {
            // Antworten kommen an Port 8711 -> binden. Host nur setzen, wenn noch leer
            // (bei mehreren Endstufen am selben Socket sendet jede mit eigener Ziel-IP).
            $want = array('BindPort' => self::PORT, 'Port' => self::PORT, 'Open' => true);
            $host = trim($this->ReadPropertyString('Host'));
            if ($host !== '' && IPS_GetProperty($parent, 'Host') === '') {
                $want['Host'] = $host;
            }
        }
        $changed = false;
        foreach ($want as $k => $v) {
            if (IPS_GetProperty($parent, $k) !== $v) {
                IPS_SetProperty($parent, $k, $v);
                $changed = true;
            }
        }
        if ($changed) {
            @IPS_ApplyChanges($parent);
        }
        if ($module === self::UDP_SOCKET && in_array(IPS_GetName($parent), array('', 'UDP Socket'), true)) {
            IPS_SetName($parent, 'Audac UDP 8711');
        }
    }

    // ---------- Variablen ----------

    private function SyncProfiles()
    {
        $p = 'ASMQ.' . $this->InstanceID . '.';
        $this->EnsureIntegerProfile($p . 'Volume', 'Intensity', ' dB', -70, 0, 1, array());
        $this->EnsureIntegerProfile($p . 'Route', 'Shuffle', '', 0, 12, 1, array(
            array(0, 'Kein Eingang', ''),
            array(1, 'Eingang 1', ''),
            array(2, 'Eingang 2', ''),
            array(3, 'Eingang 1+2', ''),
            array(4, 'Eingang 3', ''),
            array(5, 'Eingang 4', ''),
            array(6, 'Eingang 3+4', ''),
            array(7, 'Dante 1', ''),
            array(8, 'Dante 2', ''),
            array(9, 'Dante 1+2', ''),
            array(10, 'Dante 3', ''),
            array(11, 'Dante 4', ''),
            array(12, 'Dante 3+4', '')
        ));
        if (!IPS_VariableProfileExists($p . 'Temp')) {
            IPS_CreateVariableProfile($p . 'Temp', VARIABLETYPE_FLOAT);
        }
        IPS_SetVariableProfileText($p . 'Temp', '', ' °C');
        IPS_SetVariableProfileIcon($p . 'Temp', 'Temperature');
        IPS_SetVariableProfileDigits($p . 'Temp', 0);
    }

    private function SyncVariables()
    {
        $p = 'ASMQ.' . $this->InstanceID . '.';
        $n = $this->Channels();
        $temp = $this->ReadPropertyBoolean('ShowTemperature');

        $this->RegisterVariableBoolean('Online', 'Online', '~Alert.Reversed', 1);

        for ($o = 1; $o <= 4; $o++) {
            $keep = $o <= $n;
            $pos = 10 * $o;
            $this->MaintainVariable('Route' . $o, 'Ausgang ' . $o . ' Quelle', VARIABLETYPE_INTEGER, $p . 'Route', $pos, $keep);
            $this->MaintainVariable('Volume' . $o, 'Ausgang ' . $o . ' Lautstärke', VARIABLETYPE_INTEGER, $p . 'Volume', $pos + 1, $keep);
            $this->MaintainVariable('Mute' . $o, 'Ausgang ' . $o . ' Stumm', VARIABLETYPE_BOOLEAN, '~Switch', $pos + 2, $keep);
            $this->MaintainVariable('Temp' . $o, 'Ausgang ' . $o . ' Temperatur', VARIABLETYPE_FLOAT, $p . 'Temp', $pos + 3, $keep && $temp);
            if ($keep) {
                $this->EnableAction('Route' . $o);
                $this->EnableAction('Volume' . $o);
                $this->EnableAction('Mute' . $o);
            }
        }
    }

    // ---------- Hilfen ----------

    private function Address()
    {
        $a = strtoupper(trim($this->ReadPropertyString('Address')));
        return $a === '' ? 'Q001' : $a;
    }

    private function Channels()
    {
        return $this->ReadPropertyInteger('Channels') == 2 ? 2 : 4;
    }

    private function OutputNo($output)
    {
        if ($output < 1 || $output > $this->Channels()) {
            throw new Exception('Ausgang ' . $output . ' gibt es nicht (1-' . $this->Channels() . ')');
        }
        return $output;
    }

    private function Two($n)
    {
        return str_pad((string)$n, 2, '0', STR_PAD_LEFT);
    }

    private function SetIfExists($ident, $value)
    {
        if (@$this->GetIDForIdent($ident)) {
            $this->SetValueIfChanged($ident, $value);
        }
    }

    private function EnsureIntegerProfile($name, $icon, $suffix, $min, $max, $step, $assoc)
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, VARIABLETYPE_INTEGER);
        }
        IPS_SetVariableProfileIcon($name, $icon);
        IPS_SetVariableProfileText($name, '', $suffix);
        IPS_SetVariableProfileValues($name, $min, $max, $step);
        foreach (IPS_GetVariableProfile($name)['Associations'] as $a) {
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
