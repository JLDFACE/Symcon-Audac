# Audac – IP-Symcon-Modul

Bindet Audac-Geräte in IP-Symcon ein (FACE GmbH).

| Modul | Präfix | Geräte | Weg |
|---|---|---|---|
| **Audac NWP** | `ANWP` | NWP220, NWP222 (Dante-Wandpanel) | UDP Port 8711, Parent UDP Socket (automatisch) |
| **Audac SMQ** | `ASMQ` | SMQ350/500/750/1250, SMA350/500/750, PMQ | Netzwerk über die Dante-Karte ANI44XT: UDP 8711 (Parent UDP Socket, auf 8711 gebunden). Alternativ RS-232 19200 8N1 |

## Installation

*Kern-Instanzen → Modules*: `https://github.com/JLDFACE/Symcon-Audac` hinzufügen.

## Audac NWP

Instanz anlegen, IP-Adresse eintragen. Der UDP Socket wird auf `<IP>:8711` gestellt.

Variablen:
- **Eingänge:** Lautstärke (−90…0 dB) und Stumm für XLR 1, XLR 2 und Bluetooth L/R. Die Dante-Eingänge 1–4 kommen dazu, wenn das in der Instanz eingeschaltet ist.
- **Dante-Ausgänge 1–4:** Quelle, Lautstärke, Stumm.
- **Bluetooth:** Koppeln und Trennen.
- **Bluetooth-Rückmeldung:** „Bluetooth verbunden“ (ja/nein), „Bluetooth-Gerät“ (Name des Handys) und „Bluetooth-MAC“, alle 5 s abgefragt.
- **Online:** Antwort in den letzten drei Abfragen.

Funktionen: `ANWP_SetInputVolume($id, $Eingang, $dB)`, `ANWP_SetInputMute`, `ANWP_SetOutputVolume`, `ANWP_SetOutputMute`, `ANWP_SetOutputRoute($id, $Ausgang, $Eingang)`, `ANWP_BluetoothPair`, `ANWP_BluetoothDisconnect`, `ANWP_Refresh`, `ANWP_SendRaw`.

Eingangsnummern wie im Audac-Protokoll: 1/2 = XLR, 5/6 = Bluetooth L/R, 9–12 = Dante In 1–4, 0 = aus.

Protokoll: `#|NWP220>1||GET_REQ^ALL_IN^VOLUME||U|` → `#||NWP220>1|GET_RSP^ALL_IN^VOLUME|0.00^…|<CRC>|`. Das Panel hat keinen offenen TCP-Port.

Das verbundene Bluetooth-Gerät gibt es im ASCII-Protokoll nicht (`NAME`/`MAC` liefern dort leer). Es kommt nur über das binäre Protokoll, das auch Audac Touch nutzt (gleicher Port 8711, per Mitschnitt ermittelt): Parameter `4b1e` mit Datentyp `1f43` (Text), Antwort = Name + MAC; `4b1f` = Liste der bekannten Geräte. Details im Kopf von `AudacNWP/module.php`. Das Panel meldet Änderungen zusätzlich per Multicast an 239.254.222.222:8712.

## Audac SMQ

Die Endstufen mit Dante-Karte ANI44XT lassen sich über das Netzwerk steuern, genau wie mit Audac Touch: **UDP Port 8711**, gleiches ASCII-Protokoll wie über RS-232. Die Endstufe antwortet **immer an Port 8711** des Absenders. Deshalb wird der UDP Socket auf Port 8711 gebunden, und mehrere Endstufen teilen sich **einen** UDP Socket. Jede Instanz sendet an ihre eigene IP und wertet nur Antworten von dieser IP aus.

Einrichten: Instanz anlegen, IP-Adresse der Dante-Karte und **Geräteadresse** eintragen (laut Handbuch fest Q001, in der Praxis nicht: eine SMQ1250 hatte Q002 – die Adresse zeigt ein Mitschnitt von Audac Touch), Parent = UDP Socket (wird auf Port 8711 gebunden). Für die zweite Endstufe denselben UDP Socket als Parent wählen.

Ohne Dante-Karte: RS-232 (19200 8N1) über Serial Port oder Client Socket zu einem Wandler, IP-Adresse leer lassen.

Variablen je Ausgang: Quelle (Eingang 1–4, Kombinationen, Dante 1–4), Lautstärke (−70…0 dB), Stumm, Temperatur.

Funktionen: `ASMQ_SetVolume($id, $Ausgang, $dB)`, `ASMQ_VolumeUp`, `ASMQ_VolumeDown`, `ASMQ_SetMute`, `ASMQ_SetRouting($id, $Ausgang, $Eingang)`, `ASMQ_Refresh`, `ASMQ_SendRaw`.

Protokoll (SMA, SMQ & PMQ Commands manual V1.1, ergänzt per Mitschnitt von Audac Touch): `#|Q001|SYMC|GV01|0|<CRC>|` → `#|SYMC|Q001|V01|0|<CRC>|`. Prüfsumme CRC-16/ARC über alles nach `#` bis einschließlich des letzten `|`, `U` geht auch. Lautstärke als Dämpfung 0…70. Routing-Antwort hat zwei Werte (`0^7`), der zweite ist der Eingang.

## Synchronität (ab Build 2)

- Die Set-Funktionen (`ASMQ_SetVolume`, `ANWP_SetOutputMute` …) schreiben den Wert sofort in die Variable, auch wenn sie aus einem Skript aufgerufen werden. Vorher passierte das nur bei Bedienung der Variable, und die Endstufe quittiert Set-Befehle nur mit `+`. Die Instanz zeigte den neuen Wert deshalb erst nach der nächsten Abfrage.
- 0,5 s nach der letzten Änderung liest das Modul den Wert gezielt zurück (Timer `ReadBack`). Bis dahin werden Abfrage-Antworten für diesen Wert verworfen, sonst springt er kurz auf den alten Stand (Debug: „Rx verworfen“).
- Abfrage-Intervall jetzt Standard 10 s (vorher 30 s), Minimum 5 s. Bestehende Instanzen behalten ihren eingestellten Wert. Änderungen aus Audac Touch oder am Panel kommen nur über diese Abfrage, die Multicast-Meldungen des NWP (239.254.222.222:8712) wertet das Modul noch nicht aus.

## Stand

- NWP: Statusabfrage am 14.12.2026 an einem NWP220 geprüft (Symcon 9.1 auf Phoenix Contact Catan C1). Setzen von Werten noch nicht live getestet.
- Wird die Instanz per Skript/API angelegt, entsteht der UDP Socket nicht automatisch: dann einen UDP Socket anlegen und verbinden, das Modul stellt ihn ein.
- SMQ: am 14.12.2026 an einer SMQ350 (Q001) und einer SMQ1250 (Q002) über UDP/ANI44XT geprüft, Lesen vollständig; Stumm und Routing aus Symcon gesetzt und bestätigt. Setzen von Werten noch nicht aus Symcon getestet (Audac Touch setzt mit denselben Befehlen).
