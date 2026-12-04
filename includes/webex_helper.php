<?php
/**
 * Cisco Webex Meetings for NIELIT online classes.
 *
 * Setup (once, on the Webex host account that owns the 1,000-user plan):
 * 1. https://developer.webex.com → Create an Integration (not a Bot).
 * 2. Redirect URI: the URL shown on Admin → Online Classes.
 * 3. Scopes: meeting:schedules_write, meeting:schedules_read, spark:kms
 * 4. Paste Client ID and Client Secret, save, then Connect Webex.
 */

if (!function_exists('webexEnsureSchema')) {
    function webexEnsureSchema($conn): bool
    {
        if (!($conn instanceof mysqli)) {
            return false;
        }
        $sql = "CREATE TABLE IF NOT EXISTS online_class_webex (
            id INT PRIMARY KEY,
            client_id VARCHAR(160) NOT NULL DEFAULT '',
            client_secret VARCHAR(255) NOT NULL DEFAULT '',
            refresh_token TEXT NULL,
            access_token TEXT NULL,
            access_expires_at DATETIME NULL,
            host_email VARCHAR(255) NULL,
            host_display_name VARCHAR(255) NULL,
            updated_by VARCHAR(255) NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
        if (!$conn->query($sql)) {
            error_log('webexEnsureSchema: ' . $conn->error);
            return false;
        }
        $check = $conn->query('SELECT id FROM online_class_webex WHERE id = 1 LIMIT 1');
        if ($check && $check->num_rows === 0) {
            $conn->query("INSERT INTO online_class_webex (id) VALUES (1)");
        }
        return true;
    }
}

if (!function_exists('webexBrowserJoinUrl')) {
    /** Keep the meeting in the browser instead of launching the full desktop app. */
    function webexBrowserJoinUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '';
        }
        if (preg_match('/(?:^|[?&])launchApp=/i', $url)) {
            return (string) preg_replace('/launchApp=[^&]*/i', 'launchApp=false', $url);
        }
        return $url . (str_contains($url, '?') ? '&' : '?') . 'launchApp=false';
    }
}

if (!function_exists('webexSiteHost')) {
    function webexSiteHost(): string
    {
        return 'nielitbhubaneswar.webex.com';
    }
}

if (!function_exists('webexRedirectUri')) {
    function webexRedirectUri(): string
    {
        if (!function_exists('app_url')) {
            require_once __DIR__ . '/url_helper.php';
        }
        return app_url('admin/webex_connect');
    }
}

if (!function_exists('webexGetSettings')) {
    /** @return array<string,mixed> */
    function webexGetSettings($conn): array
    {
        $empty = [
            'client_id' => '',
            'client_secret' => '',
            'refresh_token' => '',
            'access_token' => '',
            'access_expires_at' => '',
            'host_email' => '',
            'host_display_name' => '',
        ];
        if (!webexEnsureSchema($conn)) {
            return $empty;
        }
        $res = $conn->query('SELECT * FROM online_class_webex WHERE id = 1 LIMIT 1');
        $row = $res ? $res->fetch_assoc() : null;
        if (!$row) {
            return $empty;
        }
        return array_merge($empty, $row);
    }
}

if (!function_exists('webexIsConnected')) {
    function webexIsConnected($conn = null): bool
    {
        if (!($conn instanceof mysqli)) {
            $conn = $GLOBALS['conn'] ?? null;
        }
        if (!($conn instanceof mysqli)) {
            return false;
        }
        $settings = webexGetSettings($conn);
        return trim((string) ($settings['refresh_token'] ?? '')) !== ''
            && trim((string) ($settings['client_id'] ?? '')) !== ''
            && trim((string) ($settings['client_secret'] ?? '')) !== '';
    }
}

if (!function_exists('webexSaveApp')) {
    /** @return array{success:bool,message:string} */
    function webexSaveApp($conn, string $clientId, string $clientSecret, string $updatedBy): array
    {
        if (!webexEnsureSchema($conn)) {
            return ['success' => false, 'message' => 'Could not prepare the Webex settings table.'];
        }
        $clientId = trim($clientId);
        $clientSecret = trim($clientSecret);
        $current = webexGetSettings($conn);
        if ($clientId === '') {
            return ['success' => false, 'message' => 'Enter the Webex Integration Client ID.'];
        }
        if ($clientSecret === '') {
            $clientSecret = (string) ($current['client_secret'] ?? '');
        }
        if ($clientSecret === '') {
            return ['success' => false, 'message' => 'Enter the Webex Integration Client Secret.'];
        }
        $stmt = $conn->prepare('UPDATE online_class_webex SET client_id = ?, client_secret = ?, updated_by = ? WHERE id = 1');
        if (!$stmt) {
            return ['success' => false, 'message' => 'Could not save Webex app details.'];
        }
        $stmt->bind_param('sss', $clientId, $clientSecret, $updatedBy);
        $ok = $stmt->execute();
        $stmt->close();
        if (!$ok) {
            return ['success' => false, 'message' => 'Could not save Webex app details.'];
        }
        $sameApp = $clientId === (string) ($current['client_id'] ?? '');
        return [
            'success' => true,
            'message' => $sameApp && webexIsConnected($conn)
                ? 'Webex app details saved. The host account is still connected.'
                : 'Webex app details saved. Click Connect Webex and sign in with the host account on the 1,000-user plan.',
        ];
    }
}

if (!function_exists('webexDisconnect')) {
    function webexDisconnect($conn): void
    {
        if (!webexEnsureSchema($conn)) {
            return;
        }
        $conn->query("UPDATE online_class_webex SET refresh_token = NULL, access_token = NULL, access_expires_at = NULL, host_email = NULL, host_display_name = NULL WHERE id = 1");
    }
}

if (!function_exists('webexHttp')) {
    /**
     * @param array<string,mixed>|string|null $body
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,json:array<string,mixed>,raw:string}
     */
    function webexHttp(string $method, string $url, $body = null, array $headers = [], bool $form = false): array
    {
        $ch = curl_init($url);
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $payload = null;
        if ($body !== null) {
            if ($form && is_array($body)) {
                $payload = http_build_query($body);
                $headerLines[] = 'Content-Type: application/x-www-form-urlencoded';
            } else {
                $payload = is_string($body) ? $body : json_encode($body);
                $headerLines[] = 'Content-Type: application/json';
            }
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_HTTPHEADER => $headerLines,
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            return ['ok' => false, 'status' => 0, 'json' => ['message' => $err !== '' ? $err : 'Webex request failed.'], 'raw' => ''];
        }
        curl_close($ch);
        $json = json_decode($raw, true);
        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'json' => is_array($json) ? $json : [],
            'raw' => $raw,
        ];
    }
}

if (!function_exists('webexErrorMessage')) {
    function webexErrorMessage(array $response, string $fallback): string
    {
        $json = $response['json'] ?? [];
        $message = trim((string) ($json['message'] ?? ''));
        $details = [];
        foreach (($json['errors'] ?? []) as $err) {
            if (is_array($err)) {
                $detail = trim((string) ($err['description'] ?? ''));
            } else {
                $detail = trim((string) $err);
            }
            if ($detail !== '' && $detail !== $message) {
                $details[] = $detail;
            }
        }
        if ($details !== []) {
            $message = trim($message . ' ' . implode(' ', $details));
        }
        if ($message === '') {
            $message = $fallback;
        }
        return $message;
    }
}

if (!function_exists('webexExchangeToken')) {
    /** @param array<string,string> $fields @return array{success:bool,message:string} */
    function webexExchangeToken($conn, array $fields): array
    {
        $settings = webexGetSettings($conn);
        $fields['client_id'] = (string) ($settings['client_id'] ?? '');
        $fields['client_secret'] = (string) ($settings['client_secret'] ?? '');
        $fields['redirect_uri'] = webexRedirectUri();
        $response = webexHttp('POST', 'https://webexapis.com/v1/access_token', $fields, [], true);
        if (empty($response['ok'])) {
            return ['success' => false, 'message' => webexErrorMessage($response, 'Webex did not accept the login.')];
        }
        $json = $response['json'];
        $access = (string) ($json['access_token'] ?? '');
        $refresh = (string) ($json['refresh_token'] ?? ($settings['refresh_token'] ?? ''));
        $expiresIn = (int) ($json['expires_in'] ?? 3600);
        if ($access === '') {
            return ['success' => false, 'message' => 'Webex did not return an access token.'];
        }
        $expiresAt = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))
            ->modify('+' . max(60, $expiresIn - 120) . ' seconds')
            ->format('Y-m-d H:i:s');
        $stmt = $conn->prepare('UPDATE online_class_webex SET access_token = ?, refresh_token = ?, access_expires_at = ? WHERE id = 1');
        if ($stmt) {
            $stmt->bind_param('sss', $access, $refresh, $expiresAt);
            $stmt->execute();
            $stmt->close();
        }
        $me = webexHttp('GET', 'https://webexapis.com/v1/people/me', null, ['Authorization' => 'Bearer ' . $access]);
        if (!empty($me['ok'])) {
            $email = (string) ($me['json']['emails'][0] ?? '');
            $name = (string) ($me['json']['displayName'] ?? '');
            $who = $conn->prepare('UPDATE online_class_webex SET host_email = ?, host_display_name = ? WHERE id = 1');
            if ($who) {
                $who->bind_param('ss', $email, $name);
                $who->execute();
                $who->close();
            }
        }
        return ['success' => true, 'message' => 'Webex host account connected.'];
    }
}

if (!function_exists('webexAccessToken')) {
    /** @return array{success:bool,message:string,token?:string} */
    function webexAccessToken($conn): array
    {
        $settings = webexGetSettings($conn);
        if (trim((string) $settings['client_id']) === '' || trim((string) $settings['client_secret']) === '') {
            return ['success' => false, 'message' => 'Save the Webex Client ID and Client Secret first, then connect the host account.'];
        }
        if (trim((string) $settings['refresh_token']) === '') {
            return ['success' => false, 'message' => 'Webex is not connected. On Online Classes, click Connect Webex and sign in with the 1,000-user host account.'];
        }
        $expires = trim((string) ($settings['access_expires_at'] ?? ''));
        $access = trim((string) ($settings['access_token'] ?? ''));
        $stillValid = false;
        if ($access !== '' && $expires !== '') {
            $exp = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $expires, new DateTimeZone('Asia/Kolkata'));
            $stillValid = $exp instanceof DateTimeImmutable && $exp > new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
        }
        if ($stillValid) {
            return ['success' => true, 'message' => '', 'token' => $access];
        }
        $refreshed = webexExchangeToken($conn, [
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $settings['refresh_token'],
        ]);
        if (empty($refreshed['success'])) {
            return $refreshed;
        }
        $fresh = webexGetSettings($conn);
        return ['success' => true, 'message' => '', 'token' => (string) ($fresh['access_token'] ?? '')];
    }
}

if (!function_exists('webexAuthorizeUrl')) {
    function webexAuthorizeUrl($conn, string $state): string
    {
        $settings = webexGetSettings($conn);
        $query = http_build_query([
            'client_id' => (string) ($settings['client_id'] ?? ''),
            'response_type' => 'code',
            'redirect_uri' => webexRedirectUri(),
            'scope' => 'meeting:schedules_write meeting:schedules_read spark:kms',
            'state' => $state,
        ]);
        return 'https://webexapis.com/v1/authorize?' . $query;
    }
}

if (!function_exists('webexPrepareMeeting')) {
    /**
     * Create or update the Webex meeting for a class.
     *
     * @return array{success:bool,message:string,join_url?:string,meeting_id?:string,host_key?:string}
     */
    function webexPrepareMeeting($conn, string $title, string $scheduledAt, int $durationMinutes, string $existingMeetingId = ''): array
    {
        $token = webexAccessToken($conn);
        if (empty($token['success'])) {
            return ['success' => false, 'message' => (string) ($token['message'] ?? 'Webex is not connected.')];
        }
        $tz = new DateTimeZone('Asia/Kolkata');
        $start = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $scheduledAt, $tz);
        if (!$start) {
            return ['success' => false, 'message' => 'Invalid class time for Webex.'];
        }
        $now = new DateTimeImmutable('now', $tz);
        $movedForward = false;
        if ($start <= $now->modify('+2 minutes')) {
            $start = $now->modify('+5 minutes');
            $movedForward = true;
        }
        $end = $start->modify('+' . max(15, $durationMinutes) . ' minutes');
        $body = [
            'title' => $title,
            'start' => $start->format('Y-m-d H:i:s'),
            'end' => $end->format('Y-m-d H:i:s'),
            'timezone' => 'Asia/Kolkata',
            'scheduledType' => 'meeting',
            'enabledJoinBeforeHost' => true,
            'joinBeforeHostMinutes' => 15,
            'enableConnectAudioBeforeHost' => true,
            'unlockedMeetingJoinSecurity' => 'allowJoin',
            'sendEmail' => false,
            'siteUrl' => webexSiteHost(),
        ];
        $auth = ['Authorization' => 'Bearer ' . $token['token']];
        $existingMeetingId = trim($existingMeetingId);
        if ($existingMeetingId !== '') {
            $updated = webexHttp('PUT', 'https://webexapis.com/v1/meetings/' . rawurlencode($existingMeetingId), $body, $auth);
            if (!empty($updated['ok'])) {
                $updatedResult = webexMeetingResult($updated['json'], 'Webex meeting updated.');
                $updatedResult['scheduled_at'] = $start->format('Y-m-d H:i:s');
                return $updatedResult;
            }
        }
        $created = webexHttp('POST', 'https://webexapis.com/v1/meetings', $body, $auth);
        if (empty($created['ok']) && stripos(webexErrorMessage($created, ''), 'before current time') !== false) {
            $start = (new DateTimeImmutable('now', $tz))->modify('+10 minutes');
            $end = $start->modify('+' . max(15, $durationMinutes) . ' minutes');
            $body['start'] = $start->format('Y-m-d H:i:s');
            $body['end'] = $end->format('Y-m-d H:i:s');
            $movedForward = true;
            $created = webexHttp('POST', 'https://webexapis.com/v1/meetings', $body, $auth);
        }
        if (empty($created['ok'])) {
            return ['success' => false, 'message' => webexErrorMessage($created, 'Webex could not create the meeting.')];
        }
        $whenLabel = $start->format('d M Y, h:i A');
        $createdMessage = $movedForward
            ? 'Webex meeting created. The chosen time had already passed, so the class starts at ' . $whenLabel . '.'
            : 'Online class created on Webex. Students use the portal join link.';
        $result = webexMeetingResult($created['json'], $createdMessage);
        if (!empty($result['success'])) {
            $result['scheduled_at'] = $start->format('Y-m-d H:i:s');
        }
        if (!empty($result['success'])) {
            $host = strtolower((string) parse_url((string) $result['join_url'], PHP_URL_HOST));
            $expected = webexSiteHost();
            if ($host !== '' && $host !== $expected && !str_ends_with($host, '.' . $expected)) {
                $result['message'] = 'Webex meeting created, but the join link is on ' . $host
                    . '. Sign in with a host account on ' . $expected . ' and save the class again.';
            }
        }
        return $result;
    }
}

if (!function_exists('webexMeetingResult')) {
    /** @param array<string,mixed> $json @return array{success:bool,message:string,join_url:string,meeting_id:string,host_key:string} */
    function webexMeetingResult(array $json, string $message): array
    {
        $join = trim((string) ($json['webLink'] ?? ''));
        $id = trim((string) ($json['id'] ?? ''));
        if ($join === '' || $id === '') {
            return ['success' => false, 'message' => 'Webex did not return a join link.'];
        }
        return [
            'success' => true,
            'message' => $message,
            'join_url' => $join,
            'meeting_id' => $id,
            'host_key' => trim((string) ($json['hostKey'] ?? '')),
        ];
    }
}

if (!function_exists('webexStoreClassMeeting')) {
    /** @param array{join_url?:string,meeting_id?:string,host_key?:string} $meeting */
    function webexStoreClassMeeting($conn, int $classId, array $meeting): void
    {
        if ($classId <= 0) {
            return;
        }
        $url = (string) ($meeting['join_url'] ?? '');
        $meetingId = (string) ($meeting['meeting_id'] ?? '');
        $hostKey = (string) ($meeting['host_key'] ?? '');
        $stmt = $conn->prepare('UPDATE online_classes SET external_join_url = ?, external_meeting_id = ?, external_host_key = ?, platform = ? WHERE id = ?');
        if (!$stmt) {
            return;
        }
        $platform = 'Webex';
        $stmt->bind_param('ssssi', $url, $meetingId, $hostKey, $platform, $classId);
        $stmt->execute();
        $stmt->close();
    }
}
