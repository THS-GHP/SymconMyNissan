<?php

declare(strict_types=1);
/**
 * MyNissan - Anbindung von Nissan-Fahrzeugen (Leaf ab ~2019, Ariya) an IP-Symcon
 * über die NissanConnect-Cloud (EU/My-Nissan-Login mit PKCE, Kamereon-Endpunkte).
 *
 * Technische Grundlage: dartnissanconnect (https://github.com/Tobiaswk/dartnissanconnect)
 * Inoffizielle API - Nissan kann Endpunkte und Keys jederzeit aendern.
 *
 * Mindest-Abfrageintervall: 10-15 Minuten (Rate-Limit!).
 */

define('NSC_AUTH_BASE', 'https://login.mynissan-account.com');
define('NSC_CLIENT_ID', 'ZM3WK7ax1OtQKYQ8Qqzcv5VgiA8a');
define('NSC_CLIENT', 'mynissanapp');
define('NSC_REDIRECT_URI', 'com://wso2.service.nci');
define('NSC_SCOPE', 'openid name profile email offline_access');
define('NSC_CAR_ADAPTER', 'https://alliance-platform-caradapter-prod.apps.eu2.kamereon.io/car-adapter');
define('NSC_USER_ADAPTER', 'https://alliance-platform-usersadapter-prod.apps.eu2.kamereon.io/user-adapter');
define('NSC_BFF_WEB', 'https://nci-bff-web-prod.apps.eu2.kamereon.io/bff-web');

class MyNissan extends IPSModule
{
    // ===== Lebenszyklus =====================================================

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Email', '');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyString('VIN', '');
        $this->RegisterPropertyString('VehicleList', '[]'); // Cache: gefundene Fahrzeuge
        $this->RegisterPropertyInteger('Interval', 900);    // Sekunden, min 600
        $this->RegisterPropertyInteger('Zieltemperatur', 21);

        $this->RegisterTimer('UpdateTimer', 0, 'NSC_Update($_IPS[\'TARGET\']);');

        // Eigene Variablenprofile (native IPS-Funktionen)
        if (!IPS_VariableProfileExists('NSC.km')) {
            IPS_CreateVariableProfile('NSC.km', 2); // 2 = Float
            IPS_SetVariableProfileValues('NSC.km', 0.0, 2000.0, 0.1);
            IPS_SetVariableProfileText('NSC.km', '', ' km');
        }
        if (!IPS_VariableProfileExists('NSC.temp')) {
            IPS_CreateVariableProfile('NSC.temp', 1); // 1 = Integer
            IPS_SetVariableProfileValues('NSC.temp', 16, 27, 1);
            IPS_SetVariableProfileText('NSC.temp', '', ' °C');
        }

        // Variablen
        $this->RegisterVariableInteger('BatteryLevel', 'Akkustand', '~Intensity.100');
        $this->RegisterVariableFloat('RangeHvacOff', 'Reichweite (konditioniert)', 'NSC.km');
        $this->RegisterVariableFloat('RangeHvacOn', 'Reichweite (ohne Klima)', 'NSC.km');
        $this->RegisterVariableBoolean('PlugStatus', 'Stecker', '~Switch');
        $this->RegisterVariableBoolean('Charging', 'Laedt', '~Switch');
        $this->RegisterVariableInteger('TimeToFull', 'Restladezeit (Minuten)', '');
        $this->RegisterVariableInteger('Odometer', 'Kilometerstand', '');
        $this->RegisterVariableString('LastUpdate', 'Letzte Aktualisierung', '');

        // Schaltbare Variablen (mit Aktion)
        $this->RegisterVariableBoolean('ChargeControl', 'Laden', '~Switch');
        $this->EnableAction('ChargeControl');
        $this->RegisterVariableBoolean('ClimateControl', 'Klimatisierung', '~Switch');
        $this->EnableAction('ClimateControl');
        $this->RegisterVariableInteger('TargetTemperature', 'Zieltemperatur', 'NSC.temp');
        $this->EnableAction('TargetTemperature');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $interval = max(600, $this->ReadPropertyInteger('Interval'));
        $valid = $this->ReadPropertyString('Email') !== ''
            && $this->ReadPropertyString('Password') !== ''
            && $this->ReadPropertyString('VIN') !== '';

        if ($valid) {
            $this->SetStatus(102); // wird ggf. im Update korrigiert
            $this->SetTimerInterval('UpdateTimer', $interval * 1000);

            // Zieltemperatur-Variable mit konfiguriertem Wert initialisieren
            $tempId = @$this->GetIDForIdent('TargetTemperature');
            if ($tempId !== false && GetValue($tempId) == 0) {
                SetValue($tempId, max(16, min(27, $this->ReadPropertyInteger('Zieltemperatur'))));
            }
        } else {
            $this->SetStatus(201); // inaktiv bis konfiguriert
            $this->SetTimerInterval('UpdateTimer', 0);
        }
    }

    public function RequestAction($Ident, $Value)
    {
        switch ($Ident) {
            case 'ChargeControl':
                $ok = $Value ? $this->StartCharging() : $this->StopCharging();
                if ($ok) {
                    SetValue($this->GetIDForIdent('ChargeControl'), $Value);
                }
                break;
            case 'ClimateControl':
                $ok = $Value
                    ? $this->StartClimate($this->ReadPropertyInteger('Zieltemperatur'))
                    : $this->StopClimate();
                if ($ok) {
                    SetValue($this->GetIDForIdent('ClimateControl'), $Value);
                }
                break;
            case 'TargetTemperature':
                SetValue($this->GetIDForIdent('TargetTemperature'), $Value);
                IPS_SetProperty($this->InstanceID, 'Zieltemperatur', (int) $Value);
                IPS_ApplyChanges($this->InstanceID);
                break;
            default:
                $this->SendDebug('RequestAction', 'Unbekannter Ident: ' . $Ident, 0);
        }
    }

    public function Destroy()
    {
        $this->ForceStopTimer('UpdateTimer');
        parent::Destroy();
    }

    // ===== Public PHP-Befehle ==============================================

    /** Daten abrufen (wird vom Timer aufgerufen). */
    public function Update()
    {
        try {
            $token = $this->GetTokens();
            $vin = $this->ReadPropertyString('VIN');

            // Batterie-/Ladestatus
            $status = $this->RequestAPI(
                NSC_CAR_ADAPTER . '/v1/cars/' . $vin . '/battery-status',
                'GET',
                $token,
                null,
                4   // max. Versuche (mit Re-Login)
            );
            $a = $status['data']['attributes'];

            SetValue($this->GetIDForIdent('BatteryLevel'), (int) ($a['batteryLevel'] ?? 0));
            SetValue($this->GetIDForIdent('RangeHvacOff'), (float) ($a['rangeHvacOff'] ?? 0));
            SetValue($this->GetIDForIdent('RangeHvacOn'), (float) ($a['rangeHvacOn'] ?? 0));
            SetValue($this->GetIDForIdent('PlugStatus'), (int) ($a['plugStatus'] ?? 0) !== 0);
            SetValue($this->GetIDForIdent('Charging'), (int) ($a['chargeStatus'] ?? 0) !== 0);
            SetValue($this->GetIDForIdent('TimeToFull'),
                (int) ($a['timeRequiredToFullNormal']
                    ?? $a['timeRequiredToFullSlow']
                    ?? $a['timeRequiredToFullFast']
                    ?? 0));
            SetValue($this->GetIDForIdent('LastUpdate'), (string) ($a['lastUpdateTime'] ?? ''));

            // Cockpit (Kilometerstand) - optional, Fehler ignorieren
            try {
                $cockpit = $this->RequestAPI(
                    NSC_CAR_ADAPTER . '/v1/cars/' . $vin . '/cockpit',
                    'GET',
                    $token,
                    null,
                    1
                );
                $ca = $cockpit['data']['attributes'] ?? [];
                $this->SendDebug('Cockpit', 'Rohdaten: ' . json_encode($ca), 0);
                // Nissan Leaf liefert 'totalMileage' (km) statt 'odometer'
                $odo = $ca['totalMileage'] ?? $ca['odometer'] ?? null;
                if ($odo !== null) {
                    if (isset($ca['odometerMultiplier'])) {
                        $odo = $odo * $ca['odometerMultiplier'];
                    }
                    SetValue($this->GetIDForIdent('Odometer'), (int) $odo);
                }
            } catch (Exception $e) {
                $this->SendDebug('Cockpit', 'Fehler: ' . $e->getMessage(), 0);
            }

            $this->SetStatus(102);
        } catch (Exception $e) {
            $this->SendDebug('Update', $e->getMessage(), 0);
            $this->SetStatus(204); // Kommunikationsfehler
        }
    }

    /** Fahrzeugliste laden und in der Konfiguration speichern. Liefert JSON-String. */
    public function DiscoverVehicles(): string
    {
        $token = $this->GetTokens();
        $userId = $this->GetUserId($token);

        $cars = $this->RequestAPI(
            NSC_BFF_WEB . '/v5/users/' . $userId . '/cars',
            'GET',
            $token,
            null,
            1
        );

        $list = [];
        foreach ($cars['data'] as $car) {
            $list[] = [
                'vin'        => $car['vin'],
                'modelName'  => $car['modelName'],
                'nickname'   => $car['nickname'] ?? $car['modelName']
            ];
        }

        IPS_SetProperty($this->InstanceID, 'VehicleList', json_encode($list));
        IPS_ApplyChanges($this->InstanceID);

        return json_encode($list);
    }

    /** Fahrzeugdaten in der Cloud aktualisieren lassen (weckt das Fahrzeug - sparsam einsetzen!). */
    public function RefreshBatteryStatus(): bool
    {
        $token = $this->GetTokens();
        $vin = $this->ReadPropertyString('VIN');
        $this->RequestAPI(
            NSC_CAR_ADAPTER . '/v1/cars/' . $vin . '/actions/refresh-battery-status',
            'POST',
            $token,
            ['data' => ['type' => 'RefreshBatteryStatus']],
            1
        );
        return true;
    }

    public function StartCharging(): bool
    {
        return $this->ChargingAction('start');
    }

    public function StopCharging(): bool
    {
        return $this->ChargingAction('stop');
    }

    public function StartClimate(int $temperature): bool
    {
        $token = $this->GetTokens();
        $vin = $this->ReadPropertyString('VIN');
        $this->RequestAPI(
            NSC_CAR_ADAPTER . '/v1/cars/' . $vin . '/actions/hvac-start',
            'POST',
            $token,
            [
                'data' => [
                    'type' => 'HvacStart',
                    'attributes' => [
                        'action' => 'start',
                        'targetTemperature' => $temperature,
                        'startDateTime' => gmdate('Y-m-d\TH:i:s\Z', time() + 5)
                    ]
                ]
            ],
            1
        );
        return true;
    }

    public function StopClimate(): bool
    {
        $token = $this->GetTokens();
        $vin = $this->ReadPropertyString('VIN');
        $this->RequestAPI(
            NSC_CAR_ADAPTER . '/v1/cars/' . $vin . '/actions/hvac-start',
            'POST',
            $token,
            [
                'data' => [
                    'type' => 'HvacStart',
                    'attributes' => ['action' => 'cancel']
                ]
            ],
            1
        );
        return true;
    }

    /** Verbindung testen (fuer Konfigurationsformular). */
    public function TestConnection(): bool
    {
        $this->GetTokens();
        return true;
    }

    // ===== Konfigurationsformular ==========================================

    public function GetConfigurationForm()
    {
        $data = [];

        $data['elements'] = [
            [
                'type'  => 'Label',
                'label' => 'MyNissan (NissanConnect, EU) - inoffizielle API, min. 10 Minuten Abfrageintervall.'
            ],
            ['type' => 'ValidationTextBox', 'name' => 'Email', 'caption' => 'E-Mail (MyNissan-Konto)'],
            ['type' => 'PasswordTextBox', 'name' => 'Password', 'caption' => 'Passwort'],
            [
                'type' => 'Select',
                'name' => 'VIN',
                'caption' => 'Fahrzeug (VIN)',
                'options' => $this->GetVehicleOptions()
            ],
            ['type' => 'NumberSpinner', 'name' => 'Interval', 'caption' => 'Abfrageintervall (Sekunden, min. 600)'],
            ['type' => 'NumberSpinner', 'name' => 'Zieltemperatur', 'caption' => 'Zieltemperatur Klima (Grad C)'],
            [
                'type'    => 'Button',
                'caption' => 'Fahrzeuge suchen',
                'onClick' => 'NSC_DiscoverVehicles($id);'
            ],
            [
                'type'    => 'Button',
                'caption' => 'Verbindung testen',
                'onClick' => 'NSC_TestConnection($id);'
            ]
        ];

        $data['actions'] = [
            [
                'type'    => 'Button',
                'caption' => 'Jetzt Daten abrufen',
                'onClick' => 'NSC_Update($id);'
            ],
            [
                'type'    => 'Button',
                'caption' => 'Fahrzeugdaten in der Cloud aktualisieren (weckt das Fahrzeug)',
                'onClick' => 'NSC_RefreshBatteryStatus($id);'
            ],
            [
                'type'    => 'Button',
                'caption' => 'Laden starten',
                'onClick' => 'NSC_StartCharging($id);'
            ],
            [
                'type'    => 'Button',
                'caption' => 'Laden stoppen',
                'onClick' => 'NSC_StopCharging($id);'
            ]
        ];

        $data['status'] = [
            ['code' => 102, 'icon' => 'active', 'caption' => 'Verbunden'],
            ['code' => 201, 'icon' => 'inactive', 'caption' => 'Nicht konfiguriert'],
            ['code' => 204, 'icon' => 'error', 'caption' => 'Kommunikationsfehler']
        ];

        return json_encode($data);
    }

    private function GetVehicleOptions(): array
    {
        // Platzhalter, damit die Konfiguration auch vor der Fahrzeugsuche uebernommen werden kann
        $options = [
            ['caption' => 'Noch kein Fahrzeug gewaehlt (erst Fahrzeuge suchen)', 'value' => '']
        ];
        foreach (json_decode($this->ReadPropertyString('VehicleList'), true) as $v) {
            $options[] = [
                'caption' => $v['nickname'] . ' (' . $v['modelName'] . ')',
                'value'   => $v['vin']
            ];
        }
        if (count($options) === 1) {
            $vin = $this->ReadPropertyString('VIN');
            if ($vin !== '') {
                $options[] = ['caption' => $vin, 'value' => $vin];
                // Platzhalter entfernen, wenn bereits eine VIN gespeichert ist
                if ($vin !== '') {
                    array_shift($options);
                }
            }
        }
        return $options;
    }

    // ===== HTTP / Auth =====================================================

    /** @return array{client:string,bearer:string} */
    private function GetTokens(): array
    {
        $username = $this->ReadPropertyString('Email');
        $password = $this->ReadPropertyString('Password');
        if ($username === '' || $password === '') {
            throw new Exception('MyNissan: E-Mail/Passwort nicht konfiguriert.');
        }

        // PKCE
        $codeVerifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        // 1) Authorize -> sessionDataKey aus Redirect
        $authUrl = NSC_AUTH_BASE . '/oauth2/authorize?response_type=code'
            . '&redirect_uri=' . rawurlencode(NSC_REDIRECT_URI)
            . '&client_id=' . NSC_CLIENT_ID
            . '&state=request_0'
            . '&scope=openid+name+profile+email+offline_access'
            . '&code_challenge=' . $codeChallenge
            . '&code_challenge_method=S256'
            . '&locale=de_DE&brand=Nissan&client=' . NSC_CLIENT;
        $location = $this->HttpGetLocation($authUrl);
        $sessionDataKey = $this->GetQueryParam($location, 'sessionDataKey');
        if ($sessionDataKey === null) {
            throw new Exception('MyNissan: Schritt 1 fehlgeschlagen (keine sessionDataKey).');
        }

        // 2) commonauth (Login)
        $location = $this->HttpPostLocation(NSC_AUTH_BASE . '/commonauth', http_build_query([
            'regionCode'      => 'NG',
            'username'        => 'NG/' . $username,
            'userName'        => $username,
            'password'        => $password,
            'sessionDataKey'  => $sessionDataKey
        ]));
        $sessionDataKey = $this->GetQueryParam($location, 'sessionDataKey');
        if ($sessionDataKey === null) {
            throw new Exception('MyNissan: Login fehlgeschlagen (falsche Zugangsdaten?).');
        }

        // 3) Authorize mit sessionDataKey -> code
        $location = $this->HttpGetLocation(NSC_AUTH_BASE . '/oauth2/authorize?sessionDataKey=' . rawurlencode($sessionDataKey));
        $code = $this->GetQueryParam($location, 'code');
        if ($code === null) {
            throw new Exception('MyNissan: Kein Auth-Code erhalten.');
        }

        // 4) Token holen (Parameter im Query-String, leerer Body - wie dartnissanconnect)
        $tokenUrl = NSC_AUTH_BASE . '/oauth2/token?' . http_build_query([
            'redirect_uri'  => NSC_REDIRECT_URI,
            'grant_type'    => 'authorization_code',
            'client_id'     => NSC_CLIENT_ID,
            'code'          => $code,
            'code_verifier' => $codeVerifier,
            'scope'         => NSC_SCOPE
        ]);
        [$tokenStatus, $tokenResponse] = $this->HttpPostJson($tokenUrl, '', []);
        $clientToken = $tokenResponse['access_token'] ?? null;
        $idToken = $tokenResponse['id_token'] ?? null;
        if (!$clientToken || !$idToken) {
            $this->SendDebug('Token', 'Antwort: ' . substr(json_encode($tokenResponse), 0, 500), 0);
            throw new Exception('MyNissan: Keine Tokens erhalten (Antwort im Debug).');
        }

        // 5) Kamereon-Bearer-Token
        [$bearerStatus, $bearerResponse] = $this->HttpPostJson(
            NSC_BFF_WEB . '/v1/oauth2/access_token?platform=Android',
            '',
            ['Authorization: ' . $idToken],
            true
        );
        $bearer = $bearerResponse['access_token'] ?? null;
        if (!$bearer) {
            $this->SendDebug('Kamereon-Token', 'Antwort: ' . substr(json_encode($bearerResponse), 0, 500), 0);
            throw new Exception('MyNissan: Kein Kamereon-Token erhalten (Antwort im Debug).');
        }

        return ['client' => $clientToken, 'bearer' => $bearer];
    }

    private function GetUserId(array $token): string
    {
        $r = $this->RequestAPI(NSC_USER_ADAPTER . '/v1/users/current', 'GET', $token, null, 1);
        if (!isset($r['userId'])) {
            throw new Exception('MyNissan: userId nicht gefunden.');
        }
        return $r['userId'];
    }

    /** API-Request mit Bearer/Client-Token; wiederholt mit Re-Login bei Fehler. */
    private function RequestAPI(string $url, string $method, array $token, ?array $body, int $maxAttempts = 2): array
    {
        $attempts = 0;
        $lastError = '';
        while ($attempts < max(1, $maxAttempts)) {
            $attempts++;
            [$status, $json] = $this->HttpJson($url, $method, $token, $body);
            if ($status < 400 && is_array($json)) {
                return $json;
            }
            $lastError = 'HTTP ' . $status . ' ' . substr(json_encode($json), 0, 300);
            $this->SendDebug('RequestAPI', $url . ' -> ' . $lastError, 0);
            if ($attempts < max(1, $maxAttempts)) {
                $token = $this->GetTokens(); // Re-Login
            }
        }
        throw new Exception('MyNissan: ' . $lastError);
    }

    private function ChargingAction(string $action): bool
    {
        $token = $this->GetTokens();
        $vin = $this->ReadPropertyString('VIN');
        $this->RequestAPI(
            NSC_CAR_ADAPTER . '/v1/cars/' . $vin . '/actions/charging-start',
            'POST',
            $token,
            [
                'data' => [
                    'type' => 'ChargingStart',
                    'attributes' => ['action' => $action]
                ]
            ],
            1
        );
        return true;
    }

    // ---- cURL-Helfer ------------------------------------------------------

    /** GET ohne Redirect-Follow; liefert Location-Header (Header oder Cookie-Redirect). */
    private function HttpGetLocation(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_NOBODY         => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_USERAGENT      => 'okhttp/4.9.0'
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($response === false) {
            throw new Exception('MyNissan: HTTP-Fehler (GET ' . $url . ')');
        }
        $location = $this->ExtractHeader($response, 'location');
        if ($location === '' && $status >= 300 && $status < 400) {
            throw new Exception('MyNissan: Redirect ohne Location (HTTP ' . $status . ')');
        }
        return $location;
    }

    /** POST (form-encoded) ohne Redirect-Follow; liefert Location-Header. */
    private function HttpPostLocation(string $url, string $body): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_USERAGENT      => 'okhttp/4.9.0'
        ]);
        $response = curl_exec($ch);
        curl_close($ch);
        if ($response === false) {
            throw new Exception('MyNissan: HTTP-Fehler (POST ' . $url . ')');
        }
        return $this->ExtractHeader($response, 'location');
    }

    /** POST, liefert [status, json-decoded body]. */
    private function HttpPostJson(string $url, string $body, array $headers, bool $vndApi = false): array
    {
        $defaultHeaders = $vndApi
            ? ['Content-Type: application/vnd.api+json']
            : ['Content-Type: application/x-www-form-urlencoded'];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => array_merge($defaultHeaders, $headers),
            CURLOPT_USERAGENT      => 'okhttp/4.9.0'
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($response === false) {
            throw new Exception('MyNissan: HTTP-Fehler (POST ' . $url . ')');
        }
        return [$status, json_decode($response, true)];
    }

    /** GET/POST gegen Kamereon-API; liefert [status, json]. */
    private function HttpJson(string $url, string $method, array $token, ?array $body): array
    {
        $headers = [
            'Authorization: Bearer ' . $token['bearer'],
            'client-token: ' . $token['client'],
            'Content-Type: application/vnd.api+json'
        ];
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT         => 30,
            CURLOPT_HTTPHEADER      => $headers,
            CURLOPT_USERAGENT      => 'okhttp/4.9.0'
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $opts[CURLOPT_POSTFIELDS] = json_encode($body ?? new stdClass());
        }
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($response === false) {
            return [0, null];
        }
        return [$status, json_decode($response, true)];
    }

    private function ExtractHeader($response, string $name): string
    {
        $lines = explode("\r\n", (string) $response);
        foreach ($lines as $line) {
            if ($line === '') {
                break; // Header-Teil zu Ende
            }
            if (stripos($line, $name . ':') === 0) {
                return trim(substr($line, strlen($name) + 1));
            }
        }
        return '';
    }

    private function GetQueryParam(string $url, string $param): ?string
    {
        $q = parse_url($url, PHP_URL_QUERY);
        if ($q === null) {
            return null;
        }
        parse_str($q, $params);
        return $params[$param] ?? null;
    }
}

// Hinweis: Public-Methoden (Update, DiscoverVehicles, TestConnection,
// RefreshBatteryStatus, StartCharging, StopCharging, StartClimate, StopClimate)
// werden von IP-Symcon automatisch ueber den Modul-Prefix als globale Funktionen
// mit der InstanceID als erstem Parameter verfuegbar gemacht:
//   NSC_Update($id), NSC_DiscoverVehicles($id), NSC_TestConnection($id),
//   NSC_RefreshBatteryStatus($id), NSC_StartCharging($id), NSC_StopCharging($id),
//   NSC_StartClimate($id, $temperatur), NSC_StopClimate($id)

