<?php
/**
 * Production ENCRYPTION_KEY Migration Tool
 *
 * Remediates Bug #1 by safely migrating all encrypted database settings to a new,
 * cryptographically strong ENCRYPTION_KEY without data loss, downtime, or secret exposure.
 *
 * Usage:
 *   CLI: php scripts/migrate_production_encryption_key.php [--dry-run] [--execute]
 *
 * Options:
 *   --dry-run   (Default) Simulates the migration, verifies decryption and re-encryption
 *               symmetry, and verifies database connectivity without altering any data.
 *   --execute   Performs the migration, creates automatic backups, updates settings table,
 *               and updates app/.env with the new ENCRYPTION_KEY.
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Access Denied: This migration tool can only be executed via the command line (CLI).\n");
}

$rootDir = dirname(__DIR__);
$envPath = $rootDir . '/app/.env';
$backupDir = $rootDir . '/backups';

if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0750, true);
}

$isExecute = in_array('--execute', $argv, true);
$isDryRun = !$isExecute;

echo "=================================================================\n";
echo "Cloud Aspire - Production ENCRYPTION_KEY Migration Utility\n";
echo "Mode: " . ($isExecute ? "EXECUTE (Live Migration)" : "DRY-RUN (Safe Simulation)") . "\n";
echo "=================================================================\n\n";

if (!file_exists($envPath)) {
    die("[FATAL] Configuration file not found at: {$envPath}\n");
}

// 1. Parse current .env
$envContent = file_get_contents($envPath);
$envLines = explode("\n", $envContent);
$env = [];
foreach ($envLines as $line) {
    $line = trim($line);
    if (!$line || strpos($line, '#') === 0) continue;
    if (strpos($line, '=') !== false) {
        list($k, $v) = explode('=', $line, 2);
        $env[trim($k)] = trim($v, " \t\n\r\0\x0B'\"");
    }
}

$oldKey = $env['ENCRYPTION_KEY'] ?? '';
if (empty($oldKey)) {
    die("[FATAL] Current ENCRYPTION_KEY is empty or not found in app/.env!\n");
}

echo "[1/6] Current ENCRYPTION_KEY loaded (Length: " . strlen($oldKey) . " chars)\n";

// 2. Connect to Database
$dbHost = $env['DB_HOST'] ?? 'localhost';
$dbName = $env['DB_NAME'] ?? '';
$dbUser = $env['DB_USER'] ?? '';
$dbPass = $env['DB_PASS'] ?? '';

if (empty($dbName) || empty($dbUser)) {
    die("[FATAL] Database connection parameters incomplete in app/.env!\n");
}

try {
    $pdo = new PDO("mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
    echo "[2/6] Database connected: {$dbName}@{$dbHost}\n";
} catch (PDOException $e) {
    die("[FATAL] Database connection failed: " . $e->getMessage() . "\n");
}

// Cryptographic helpers
function aesDecrypt(string $encoded, string $keyStr): ?string {
    if (empty($encoded) || empty($keyStr)) return null;
    $data = base64_decode($encoded, true);
    if ($data === false || strlen($data) < 17) return null;
    $iv = substr($data, 0, 16);
    $ciphertext = substr($data, 16);
    $key = hash('sha256', $keyStr, true);
    $decrypted = openssl_decrypt($ciphertext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    return $decrypted !== false ? $decrypted : null;
}

function aesEncrypt(string $plaintext, string $keyStr): string {
    $key = hash('sha256', $keyStr, true);
    $iv = random_bytes(16);
    $ciphertext = openssl_encrypt($plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    return base64_encode($iv . $ciphertext);
}

// 3. Scan encrypted settings
$targetKeys = ['mail_smtp_password', 'google_secret_key'];
$recordsToMigrate = [];

foreach ($targetKeys as $k) {
    $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM settings WHERE setting_key = ?");
    $stmt->execute([$k]);
    $row = $stmt->fetch();
    if ($row && !empty($row['setting_value'])) {
        $ciphertext = $row['setting_value'];
        $plaintext = aesDecrypt($ciphertext, $oldKey);
        if ($plaintext === null) {
            echo "  [WARNING] Setting '{$k}' exists but could not be decrypted with current key.\n";
            continue;
        }
        $recordsToMigrate[$k] = [
            'plaintext' => $plaintext,
            'old_ciphertext_len' => strlen($ciphertext),
            'plaintext_len' => strlen($plaintext)
        ];
        echo "[3/6] Target setting identified: '{$k}' (Plaintext length: " . strlen($plaintext) . " chars, confidential)\n";
    }
}

if (empty($recordsToMigrate)) {
    echo "[3/6] No active encrypted records found in settings table. (Nothing to migrate)\n";
}

// 4. Generate New 256-bit Key
$newKey = bin2hex(random_bytes(32));
echo "[4/6] Generated new cryptographically secure ENCRYPTION_KEY (64 hex characters)\n";

// 5. Verify re-encryption symmetry
$reEncrypted = [];
foreach ($recordsToMigrate as $k => $info) {
    $newCiphertext = aesEncrypt($info['plaintext'], $newKey);
    $verifyPlaintext = aesDecrypt($newCiphertext, $newKey);
    if ($verifyPlaintext !== $info['plaintext']) {
        die("[FATAL] Crypto symmetry test failed for '{$k}'! Migration aborted.\n");
    }
    $reEncrypted[$k] = $newCiphertext;
    echo "  Tested: '{$k}' successfully re-encrypted (New ciphertext: " . strlen($newCiphertext) . " chars)\n";
}
echo "[5/6] All cryptographic symmetry verifications PASSED.\n";

// 6. Execute or Dry-Run
if ($isDryRun) {
    echo "\n-----------------------------------------------------------------\n";
    echo "DRY-RUN COMPLETE: All checks passed. Zero database or file modifications made.\n";
    echo "To perform the actual live migration, execute:\n";
    echo "  php scripts/migrate_production_encryption_key.php --execute\n";
    echo "-----------------------------------------------------------------\n";
    exit(0);
}

// EXECUTE MODE
$timestamp = date('Ymd_His');

// Create backups
$envBackupFile = $backupDir . "/app_env_backup_{$timestamp}.env";
copy($envPath, $envBackupFile);
echo "\n[BACKUP] app/.env copied to: {$envBackupFile}\n";

$settingsBackupFile = $backupDir . "/settings_backup_{$timestamp}.json";
$allSettings = $pdo->query("SELECT * FROM settings")->fetchAll();
file_put_contents($settingsBackupFile, json_encode($allSettings, JSON_PRETTY_PRINT));
echo "[BACKUP] settings table dumped to: {$settingsBackupFile}\n";

// Update settings table
$pdo->beginTransaction();
try {
    foreach ($reEncrypted as $k => $newCipher) {
        $upd = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = ?");
        $upd->execute([$newCipher, $k]);
        echo "  [DB UPDATE] Setting '{$k}' updated in database.\n";
    }
    $pdo->commit();
    echo "[6/6] Database transaction committed successfully.\n";
} catch (Exception $e) {
    $pdo->rollBack();
    die("[FATAL] Database transaction failed and was rolled back: " . $e->getMessage() . "\n");
}

// Update app/.env
$newLines = [];
$replaced = false;
foreach ($envLines as $line) {
    if (preg_match('/^\s*ENCRYPTION_KEY\s*=/', $line)) {
        $newLines[] = "ENCRYPTION_KEY=" . $newKey;
        $replaced = true;
    } else {
        $newLines[] = $line;
    }
}
if (!$replaced) {
    $newLines[] = "ENCRYPTION_KEY=" . $newKey;
}
file_put_contents($envPath, implode("\n", $newLines));
echo "[6/6] Updated app/.env with new ENCRYPTION_KEY.\n";

// Final Live Decryption Verification
echo "\n=================================================================\n";
echo "FINAL POST-MIGRATION VERIFICATION\n";
echo "=================================================================\n";

foreach ($recordsToMigrate as $k => $info) {
    $stmt = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
    $stmt->execute([$k]);
    $liveCipher = $stmt->fetchColumn();
    
    $livePlaintext = aesDecrypt($liveCipher, $newKey);
    $oldKeyAttempt = aesDecrypt($liveCipher, $oldKey);
    
    if ($livePlaintext === $info['plaintext'] && $oldKeyAttempt === null) {
        echo "  PASS: '{$k}' decrypts with NEW key. Compromised OLD key fails safely.\n";
    } else {
        echo "  FAIL: Live verification check failed for '{$k}'!\n";
        exit(1);
    }
}

echo "\nSUCCESS: Production ENCRYPTION_KEY migration completed with ZERO data loss.\n";
