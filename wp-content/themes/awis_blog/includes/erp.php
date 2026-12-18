<?php
/**
 * ERP client: the only file that talks to the ERP.
 *
 * Three modes, chosen in includes/config.php:
 *   ERP_MODE 'fake'    answers from data/fake-erp/students.json. Laptop testing only.
 *   ERP_MODE 'direct'  reads the ERP database itself (same server). See erp-direct.php.
 *   ERP_MODE 'live'    calls a separate ERP API over HTTPS with the API key.
 *
 * Every public function returns an array, or null when the ERP could not be
 * reached or sent back something unusable. Callers treat null as "ERP down".
 *
 * Never log or store dates of birth, passwords or OTP codes.
 */

function erp_cfg(string $name, $default = null)
{
    return defined($name) ? constant($name) : $default;
}

function erp_is_fake(): bool
{
    return erp_cfg('ERP_MODE', 'fake') === 'fake';
}

require_once __DIR__ . '/erp-direct.php';

/** Register numbers are compared in upper case with no spaces. */
function erp_normalise_reg(string $reg): string
{
    return strtoupper((string) preg_replace('/\s+/', '', $reg));
}

/* ---------------------------------------------------------------------------
 * Public functions. The rest of the site calls only these.
 * ------------------------------------------------------------------------- */

/** First-time activation and password reset: register number + DOB (YYYY-MM-DD). */
function erp_verify_student(string $reg, string $dob): ?array
{
    if (erp_is_fake()) {
        $s = erp_fake_find_student($reg);
        if ($s === false) {
            return null;
        }
        if ($s === null || !hash_equals((string) ($s['dob'] ?? ''), $dob)) {
            return ['match' => false];
        }
        return ['match' => true] + erp_public_student($s);
    }

    if (erp_is_direct()) {
        return erp_direct_verify_student(erp_normalise_reg($reg), $dob);
    }

    $r = erp_post('verify-student', ['register_number' => $reg, 'dob' => $dob]);
    if ($r === null || !array_key_exists('match', $r)) {
        return null;
    }
    return empty($r['match']) ? ['match' => false] : ['match' => true] + erp_public_student($r);
}

/** Every later login: is this register number still an active student? */
function erp_get_student(string $reg): ?array
{
    if (erp_is_fake()) {
        $s = erp_fake_find_student($reg);
        if ($s === false) {
            return null;
        }
        return $s === null ? ['found' => false] : ['found' => true] + erp_public_student($s);
    }

    if (erp_is_direct()) {
        return erp_direct_get_student($reg);
    }

    $r = erp_post('get-student', ['register_number' => $reg]);
    if ($r === null || !array_key_exists('found', $r)) {
        return null;
    }
    return empty($r['found']) ? ['found' => false] : ['found' => true] + erp_public_student($r);
}

/** Send a one-time code to the student's registered mobile. */
function erp_send_otp(string $reg): ?array
{
    if (erp_is_fake()) {
        $s = erp_fake_find_student($reg);
        if ($s === false) {
            return null;
        }
        if ($s === null) {
            return ['sent' => false];
        }
        // No SMS in fake mode: the code is shown on screen instead.
        $code = (string) random_int(100000, 999999);
        $ref  = bin2hex(random_bytes(8));
        $_SESSION['erp_fake_otp'][$ref] = [
            'hash'    => password_hash($code, PASSWORD_DEFAULT),
            'expires' => time() + 600,
        ];
        return ['sent' => true, 'reference' => $ref, 'test_code' => $code];
    }

    if (erp_is_direct()) {
        return erp_direct_send_otp($reg);
    }

    $r = erp_post('send-otp', ['register_number' => $reg]);
    if ($r === null || !array_key_exists('sent', $r)) {
        return null;
    }
    return [
        'sent'      => !empty($r['sent']),
        'reference' => (string) ($r['reference'] ?? ''),
    ];
}

/** Check the code the student typed. */
function erp_verify_otp(string $reference, string $code): ?array
{
    if (erp_is_fake()) {
        if (erp_cfg('ERP_FAKE_DOWN', false)) {
            return null;
        }
        $otp = $_SESSION['erp_fake_otp'][$reference] ?? null;
        $ok  = $otp && $otp['expires'] > time() && password_verify($code, $otp['hash']);
        if ($ok) {
            unset($_SESSION['erp_fake_otp'][$reference]);
        }
        return ['valid' => (bool) $ok];
    }

    if (erp_is_direct()) {
        return erp_direct_verify_otp($reference, $code);
    }

    $r = erp_post('verify-otp', ['reference' => $reference, 'code' => $code]);
    if ($r === null || !array_key_exists('valid', $r)) {
        return null;
    }
    return ['valid' => !empty($r['valid'])];
}

/** Coordinator login: checked against the ERP every time, never stored. */
function erp_verify_staff(string $username, string $password): ?array
{
    if (erp_is_fake()) {
        $data = erp_fake_data();
        if ($data === null) {
            return null;
        }
        foreach ($data['staff'] ?? [] as $st) {
            if (strcasecmp((string) $st['username'], $username) === 0
                && hash_equals((string) $st['password'], $password)) {
                return [
                    'valid'            => true,
                    'name'             => (string) $st['name'],
                    'institution_code' => (string) $st['institution_code'],
                    'is_coordinator'   => !empty($st['is_coordinator']),
                ];
            }
        }
        return ['valid' => false];
    }

    if (erp_is_direct()) {
        return erp_direct_verify_staff($username, $password);
    }

    $r = erp_post('verify-staff', ['username' => $username, 'password' => $password]);
    if ($r === null || !array_key_exists('valid', $r)) {
        return null;
    }
    return [
        'valid'            => !empty($r['valid']),
        'name'             => (string) ($r['name'] ?? ''),
        'institution_code' => (string) ($r['institution_code'] ?? ''),
        'institution_name' => (string) ($r['institution_name'] ?? ''),
        'is_coordinator'   => !empty($r['is_coordinator']),
    ];
}

/** Get institution display name by its numeric code/id. */
function erp_get_institution_name(string $code): string
{
    $code = trim($code);
    if ($code === '' || $code === '0') {
        return '';
    }
    if (erp_is_direct() && function_exists('erp_direct_institution')) {
        try {
            $info = erp_direct_institution((int) $code);
            if (!empty($info['insti_name'])) {
                return (string) $info['insti_name'];
            }
            if (!empty($info['insti_short_name'])) {
                return (string) $info['insti_short_name'];
            }
        } catch (\Throwable $e) {}
    }
    return '';
}

/* ---------------------------------------------------------------------------
 * Internals
 * ------------------------------------------------------------------------- */

/**
 * Keep only the fields the website is allowed to store.
 * DOB, phone numbers and addresses are dropped here, whatever the ERP sends.
 */
function erp_public_student(array $s): array
{
    return [
        'register_number'  => erp_normalise_reg((string) ($s['register_number'] ?? '')),
        'display_name'     => trim((string) ($s['display_name'] ?? '')),
        'institution_code' => (string) ($s['institution_code'] ?? ''),
        'institution_name' => (string) ($s['institution_name'] ?? ''),
        'program'          => (string) ($s['program'] ?? ''),
        'class_label'      => (string) ($s['class_label'] ?? ''),
        'active'           => !empty($s['active']),
        'minor'            => !empty($s['minor']),
        'consent'          => !empty($s['consent']),
    ];
}

/** Live mode: one POST to the ERP. */
function erp_post(string $endpoint, array $payload): ?array
{
    $base = rtrim((string) erp_cfg('ERP_BASE_URL', ''), '/');
    $key  = (string) erp_cfg('ERP_API_KEY', '');
    if ($base === '' || $key === '') {
        erp_log($endpoint, 'ERP_BASE_URL or ERP_API_KEY is not set in config.php');
        return null;
    }
    if (!function_exists('curl_init')) {
        erp_log($endpoint, 'PHP curl extension is not enabled');
        return null;
    }

    $ch = curl_init($base . '/' . $endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Api-Key: ' . $key,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => (int) erp_cfg('ERP_TIMEOUT', 8),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $body   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error  = curl_error($ch);
    curl_close($ch);

    if ($body === false || $status !== 200) {
        erp_log($endpoint, "HTTP $status $error");
        return null;
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        erp_log($endpoint, 'reply was not JSON');
        return null;
    }
    return $data;
}

/** Fake mode: the test data file, or null if it is missing or broken. */
function erp_fake_data(): ?array
{
    static $data = null;
    if (erp_cfg('ERP_FAKE_DOWN', false)) {
        return null; // Lets you test "ERP is down" screens.
    }
    if ($data !== null) {
        return $data;
    }
    $path = (string) erp_cfg('ERP_FAKE_DATA', dirname(__DIR__) . '/data/fake-erp/students.json');
    if (!is_file($path)) {
        erp_log('fake', "test data file not found: $path");
        return null;
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        erp_log('fake', 'test data file is not valid JSON');
        return null;
    }
    return $data = $decoded;
}

/**
 * Fake mode: find a student. Returns the record, null when not found,
 * or false when the fake ERP is "down".
 */
function erp_fake_find_student(string $reg)
{
    $data = erp_fake_data();
    if ($data === null) {
        return false;
    }
    $reg = erp_normalise_reg($reg);
    foreach ($data['students'] ?? [] as $s) {
        if (erp_normalise_reg((string) ($s['register_number'] ?? '')) === $reg) {
            return $s;
        }
    }
    return null;
}

function erp_log(string $where, string $message): void
{
    error_log('[ERP ' . $where . '] ' . $message);
}
