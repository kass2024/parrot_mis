<?php
declare(strict_types=1);

/**
 * Daily.co REST helper for MIS meeting invitations.
 * Mirrors E-Learning-Parrot-Final DailyApiService room/token patterns.
 */

require_once __DIR__ . '/env_load.php';

function daily_env(string $key, string $default = ''): string
{
    xander_load_env_file();

    return trim((string) (xander_env_get($key) ?: $default));
}

function daily_integration_enabled(): bool
{
    $flag = strtolower(daily_env('DAILY_INTEGRATION_ENABLED', 'false'));

    return in_array($flag, ['1', 'true', 'yes', 'on'], true)
        && daily_env('DAILY_API_KEY') !== ''
        && daily_env('DAILY_DOMAIN') !== '';
}

function daily_domain(): string
{
    return rtrim(daily_env('DAILY_DOMAIN', 'xandertech.daily.co'), '/');
}

function daily_api_base(): string
{
    return rtrim(daily_env('DAILY_API_BASE_URL', 'https://api.daily.co/v1'), '/');
}

function daily_room_url(string $roomName): string
{
    return 'https://' . daily_domain() . '/' . ltrim($roomName, '/');
}

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function daily_classroom_room_properties(array $overrides = []): array
{
    // Keep this aligned with Parrot DailyApiService::classroomRoomProperties.
    // Domain-only keys (redirect_on_meeting_exit, enable_pip_ui, etc.) must NOT go here —
    // Daily returns invalid-request-error on room create/update.
    $base = [
        'enable_screenshare' => true,
        'enable_chat' => true,
        'enable_prejoin_ui' => false,
        'enable_network_ui' => false,
        'enable_people_ui' => true,
        'start_video_off' => true,
        'start_audio_off' => true,
        'lang' => daily_env('DAILY_DEFAULT_LANGUAGE', 'en') ?: 'en',
    ];

    $merged = array_merge($base, $overrides);
    foreach ([
        'redirect_on_meeting_exit',
        'enable_pip_ui',
        'enable_emoji_reactions',
    ] as $domainOnly) {
        unset($merged[$domainOnly]);
    }

    return $merged;
}

/**
 * Parrot DailyPermissionPolicy-compatible token props (host vs participant).
 *
 * @return array{
 *   is_owner: bool,
 *   start_audio_off: bool,
 *   start_video_off: bool,
 *   enable_screenshare: bool,
 *   permissions: array{hasPresence: bool, canSend: bool|list<string>, canAdmin: bool|list<string>}
 * }
 */
function daily_token_permission_props(bool $isHost): array
{
    if ($isHost) {
        return [
            'is_owner' => true,
            'start_audio_off' => false,
            'start_video_off' => false,
            'enable_screenshare' => true,
            'permissions' => [
                'hasPresence' => true,
                'canSend' => true,
                'canAdmin' => true,
            ],
        ];
    }

    // Meeting guests: mic/camera/screen allowed (unmuted on demand).
    return [
        'is_owner' => false,
        'start_audio_off' => true,
        'start_video_off' => true,
        'enable_screenshare' => true,
        'permissions' => [
            'hasPresence' => true,
            'canSend' => ['audio', 'video', 'screenVideo', 'screenAudio'],
            'canAdmin' => false,
        ],
    ];
}

/**
 * @param array<string, mixed>|null $payload
 * @return array{ok: bool, status?: int, data?: array<string, mixed>, message?: string, raw?: string}
 */
function daily_api_request(string $method, string $path, ?array $payload = null): array
{
    if (!daily_integration_enabled()) {
        return ['ok' => false, 'message' => 'Daily.co is not configured. Set DAILY_API_KEY and DAILY_DOMAIN in .env.'];
    }

    $url = daily_api_base() . '/' . ltrim($path, '/');
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'message' => 'Could not initialize Daily API request.'];
    }

    $headers = [
        'Authorization: Bearer ' . daily_env('DAILY_API_KEY'),
        'Content-Type: application/json',
        'Accept: application/json',
    ];

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => $headers,
    ]);

    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_SLASHES));
    }

    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0) {
        return ['ok' => false, 'message' => 'Daily API network error: ' . $err, 'status' => 0];
    }

    $data = [];
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }

    if ($status < 200 || $status >= 300) {
        $msg = trim((string) ($data['info'] ?? $data['error'] ?? $data['message'] ?? ('Daily API HTTP ' . $status)));
        $error = trim((string) ($data['error'] ?? ''));
        if ($error !== '' && stripos($msg, $error) === false) {
            $msg = $error . ($msg !== '' ? ': ' . $msg : '');
        }
        if ($msg === '') {
            $msg = 'Daily API HTTP ' . $status;
        }

        return ['ok' => false, 'status' => $status, 'message' => $msg, 'data' => $data, 'raw' => (string) $raw];
    }

    return ['ok' => true, 'status' => $status, 'data' => $data];
}

/**
 * @param array<string, mixed> $properties
 * @return array{ok: bool, room?: array<string, mixed>, message?: string}
 */
function daily_create_room(string $roomName, array $properties = []): array
{
    $roomName = trim($roomName);
    if ($roomName === '') {
        return ['ok' => false, 'message' => 'Room name is required.'];
    }

    $result = daily_api_request('POST', '/rooms', [
        'name' => $roomName,
        'privacy' => 'private',
        'properties' => daily_classroom_room_properties($properties),
    ]);

    if (empty($result['ok'])) {
        return ['ok' => false, 'message' => $result['message'] ?? 'Failed to create Daily room.'];
    }

    $room = $result['data'] ?? [];
    if (!is_array($room) || empty($room['name'])) {
        return ['ok' => false, 'message' => 'Daily room creation returned an invalid response.'];
    }

    if (empty($room['url'])) {
        $room['url'] = daily_room_url((string) $room['name']);
    }

    return ['ok' => true, 'room' => $room];
}

/**
 * @param array<string, mixed> $properties
 * @return array{ok: bool, token?: string, message?: string}
 */
function daily_create_meeting_token(array $properties): array
{
    $result = daily_api_request('POST', '/meeting-tokens', [
        'properties' => $properties,
    ]);

    if (empty($result['ok'])) {
        return ['ok' => false, 'message' => $result['message'] ?? 'Failed to create Daily meeting token.'];
    }

    $token = trim((string) (($result['data']['token'] ?? '') ?: ''));
    if ($token === '') {
        return ['ok' => false, 'message' => 'Daily did not return a meeting token.'];
    }

    return ['ok' => true, 'token' => $token];
}

function daily_delete_room(string $roomName): bool
{
    $roomName = trim($roomName);
    if ($roomName === '') {
        return false;
    }
    $result = daily_api_request('DELETE', '/rooms/' . rawurlencode($roomName));

    return !empty($result['ok']) || ((int) ($result['status'] ?? 0) === 404);
}

/**
 * Patch room properties (screenshare / people UI / no exit redirect).
 *
 * @param array<string, mixed> $properties
 * @return array{ok: bool, message?: string}
 */
function daily_update_room_properties(string $roomName, array $properties = []): array
{
    $roomName = trim($roomName);
    if ($roomName === '') {
        return ['ok' => false, 'message' => 'Room name is required.'];
    }

    $props = daily_classroom_room_properties($properties);
    $result = daily_api_request('POST', '/rooms/' . rawurlencode($roomName), [
        'properties' => $props,
    ]);

    if (empty($result['ok'])) {
        return ['ok' => false, 'message' => $result['message'] ?? 'Failed to update Daily room.'];
    }

    return ['ok' => true];
}

function daily_make_room_name(string $prefix = 'ccn-mis'): string
{
    $prefix = preg_replace('/[^a-z0-9\-]+/i', '-', strtolower($prefix)) ?: 'ccn-mis';
    $prefix = trim($prefix, '-');

    return substr($prefix . '-' . bin2hex(random_bytes(4)) . '-' . time(), 0, 64);
}

/**
 * Verify Google ID token via Google tokeninfo endpoint.
 *
 * @return array{ok: bool, email?: string, name?: string, picture?: string, sub?: string, message?: string}
 */
function google_verify_id_token(string $idToken): array
{
    $idToken = trim($idToken);
    $clientId = daily_env('GOOGLE_OAUTH_CLIENT_ID');
    if ($idToken === '') {
        return ['ok' => false, 'message' => 'Missing Google ID token.'];
    }
    if ($clientId === '') {
        return ['ok' => false, 'message' => 'GOOGLE_OAUTH_CLIENT_ID is not configured on the server.'];
    }

    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($idToken);
    $ch = curl_init($url);
    if ($ch === false) {
        return ['ok' => false, 'message' => 'Could not contact Google token verification.'];
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($raw) || $status !== 200) {
        return ['ok' => false, 'message' => 'Google sign-in token is invalid or expired.'];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['ok' => false, 'message' => 'Unexpected Google token response.'];
    }

    $aud = (string) ($data['aud'] ?? '');
    if ($aud !== $clientId) {
        return ['ok' => false, 'message' => 'Google token audience mismatch.'];
    }

    $email = strtolower(trim((string) ($data['email'] ?? '')));
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'message' => 'Google account email is required.'];
    }
    if (($data['email_verified'] ?? 'true') === 'false' || ($data['email_verified'] ?? true) === false) {
        return ['ok' => false, 'message' => 'Google email is not verified.'];
    }

    $name = trim((string) ($data['name'] ?? ''));
    if ($name === '') {
        $name = trim((string) (($data['given_name'] ?? '') . ' ' . ($data['family_name'] ?? '')));
    }
    if ($name === '') {
        $name = explode('@', $email)[0];
    }

    return [
        'ok' => true,
        'email' => $email,
        'name' => $name,
        'picture' => (string) ($data['picture'] ?? ''),
        'sub' => (string) ($data['sub'] ?? ''),
    ];
}
