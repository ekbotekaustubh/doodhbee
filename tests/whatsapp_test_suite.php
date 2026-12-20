<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Database;
use App\Services\WhatsAppService;

echo "========================================================\n";
echo "   DOODHBEE WHATSAPP INVOICE DISPATCH TEST SUITE        \n";
echo "========================================================\n\n";

$db = Database::getInstance();
$db->execute("UPDATE tenant_settings SET whatsapp_provider = 'browser', whatsapp_api_token = NULL, whatsapp_phone_number_id = NULL WHERE tenant_id = 1");
$service = new WhatsAppService($db);
$passed = 0;
$failed = 0;

function runTest(string $name, callable $testFn, int &$passed, int &$failed): void
{
    echo "• Running: {$name}... ";
    try {
        $testFn();
        echo "[\033[32mPASS\033[0m]\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "[\033[31mFAIL\033[0m]\n";
        echo "  Error: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n";
        $failed++;
    }
}

// TEST 1: Phone Sanitization
runTest("WhatsApp Phone Number Sanitization", function() {
    $tests = [
        '9822012345' => '919822012345',
        '+91 98220 12345' => '919822012345',
        '09822012345' => '919822012345',
        '919822012345' => '919822012345',
        '+91-98220-12345' => '919822012345',
    ];

    foreach ($tests as $input => $expected) {
        $result = WhatsAppService::sanitizePhone($input);
        if ($result !== $expected) {
            throw new \Exception("Sanitize failed for '{$input}': expected '{$expected}', got '{$result}'");
        }
    }
}, $passed, $failed);

// TEST 2: Message Formatting & UPI Link Generation
runTest("Invoice Message & UPI Link Generator", function() use ($service) {
    $dummyInvoice = [
        'id' => 101,
        'billing_month' => 11,
        'billing_year' => 2026,
        'customer_name' => 'Rahul Sharma',
        'total_units' => 45.5,
        'final_amount' => 2730.00,
        'previous_balance' => 0.00,
        'payment_status' => 'unpaid',
    ];
    $dummyTenant = [
        'business_name' => 'Krushna Dairy Farm',
    ];
    $dummySettings = [
        'upi_id' => 'krushna@oksbi',
    ];

    $msg = $service->formatInvoiceMessage($dummyInvoice, $dummyTenant, $dummySettings);

    if (!str_contains($msg, 'Krushna Dairy Farm')) {
        throw new \Exception("Message missing business name");
    }
    if (!str_contains($msg, 'Rahul Sharma')) {
        throw new \Exception("Message missing customer name");
    }
    if (!str_contains($msg, 'November 2026')) {
        throw new \Exception("Message missing billing period");
    }
    if (!str_contains($msg, '45.5 L')) {
        throw new \Exception("Message missing liters delivered");
    }
    if (!str_contains($msg, '₹2,730.00')) {
        throw new \Exception("Message missing final amount");
    }
    if (!str_contains($msg, 'krushna@oksbi')) {
        throw new \Exception("Message missing UPI ID");
    }
    if (!str_contains($msg, 'upi://pay?pa=krushna@oksbi')) {
        throw new \Exception("Message missing valid UPI payment URI");
    }
}, $passed, $failed);

// TEST 3: Enqueue Invoices into Database Queue
$testInvoiceIds = [];
runTest("Enqueue Invoices into Database whatsapp_messages", function() use ($db, $service, &$testInvoiceIds) {
    $invoices = $db->fetchAll("SELECT id FROM invoices WHERE tenant_id = 1 LIMIT 3");
    if (empty($invoices)) {
        throw new \Exception("No invoices found for tenant 1 to test enqueueing.");
    }
    $testInvoiceIds = array_map(fn($i) => (int)$i['id'], $invoices);

    // Clean any prior messages for these invoices
    $placeholders = implode(',', array_fill(0, count($testInvoiceIds), '?'));
    $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id IN ({$placeholders})", $testInvoiceIds);

    // Enqueue
    $res = $service->enqueueInvoices(1, $testInvoiceIds);

    if ($res['enqueued_count'] !== count($testInvoiceIds)) {
        throw new \Exception("Expected {$res['enqueued_count']} to equal " . count($testInvoiceIds));
    }

    // Verify records exist in database
    $rows = $db->fetchAll("SELECT * FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id IN ({$placeholders})", $testInvoiceIds);
    if (count($rows) !== count($testInvoiceIds)) {
        throw new \Exception("Database row count mismatch in whatsapp_messages");
    }

    foreach ($rows as $row) {
        if ($row['status'] !== 'pending') {
            throw new \Exception("Initial message status should be 'pending', got: " . $row['status']);
        }
        if (empty($row['recipient_phone'])) {
            throw new \Exception("Recipient phone is empty in queued message");
        }
        if (!str_contains($row['message_body'], 'Namaste')) {
            throw new \Exception("Message body is malformed in queued message");
        }
    }

    // Duplicate prevention check: Re-enqueuing the same IDs should skip them
    $resDuplicate = $service->enqueueInvoices(1, $testInvoiceIds);
    if ($resDuplicate['enqueued_count'] !== 0 || $resDuplicate['skipped_count'] !== count($testInvoiceIds)) {
        throw new \Exception("Duplicate prevention failed: Expected 0 enqueued, got {$resDuplicate['enqueued_count']}");
    }
}, $passed, $failed);

// TEST 4: Queue Statistics
runTest("WhatsApp Queue Stats Retrieval", function() use ($service) {
    $stats = $service->getQueueStats(1);
    if (!isset($stats['pending']) || !isset($stats['sent']) || !isset($stats['failed']) || !isset($stats['total'])) {
        throw new \Exception("Stats array missing required keys");
    }
    if ($stats['pending'] <= 0) {
        throw new \Exception("Expected pending count > 0 after enqueueing");
    }
}, $passed, $failed);

// TEST 5: Background Cron Worker Execution
runTest("Cron CLI Worker (scripts/process_whatsapp_queue.php)", function() use ($db, &$testInvoiceIds) {
    // Run the CLI script via shell
    $cmd = 'php8.4 ' . escapeshellarg(dirname(__DIR__) . '/scripts/process_whatsapp_queue.php') . ' --tenant=1 --limit=10 2>&1';
    $output = (string)shell_exec($cmd);

    if (!str_contains($output, '[WhatsApp Queue] Finished')) {
        throw new \Exception("Cron worker failed to execute successfully: {$output}");
    }

    // Check database status
    $placeholders = implode(',', array_fill(0, count($testInvoiceIds), '?'));
    $rows = $db->fetchAll("SELECT * FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id IN ({$placeholders})", $testInvoiceIds);

    foreach ($rows as $row) {
        if ($row['status'] !== 'sent') {
            throw new \Exception("Message #{$row['id']} status should be 'sent' after cron processing, got: {$row['status']}");
        }
        if (empty($row['sent_at'])) {
            throw new \Exception("Message #{$row['id']} missing sent_at timestamp");
        }
    }
}, $passed, $failed);

// TEST 6: Retry Mechanism for Failed Messages
runTest("Message Retry & Re-queuing", function() use ($db, $service, &$testInvoiceIds) {
    $firstId = $testInvoiceIds[0];
    $msg = $db->fetchOne("SELECT id FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ? LIMIT 1", [$firstId]);
    if (!$msg) {
        throw new \Exception("Queued message not found for retry test");
    }
    $msgId = (int)$msg['id'];

    // Simulate failure
    $db->execute("UPDATE whatsapp_messages SET status = 'failed', error_message = 'Simulated timeout', attempts = 3 WHERE id = ?", [$msgId]);

    // Retry
    $retried = $service->retryMessage($msgId, 1);
    if (!$retried) {
        throw new \Exception("retryMessage returned false");
    }

    $updated = $db->fetchOne("SELECT status, attempts, error_message FROM whatsapp_messages WHERE id = ?", [$msgId]);
    if ($updated['status'] !== 'pending' || (int)$updated['attempts'] !== 0 || $updated['error_message'] !== null) {
        throw new \Exception("Failed to reset message fields on retry: " . json_encode($updated));
    }
}, $passed, $failed);

// TEST 7: Bill Cryptographic Token Generation & Verification
runTest("Public Bill Token Generator & Anti-Tamper Verification", function() use ($db) {
    $inv = $db->fetchOne("SELECT id, tenant_id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    if (!$inv) {
        throw new \Exception("No invoice found for token verification test");
    }
    $invId = (int)$inv['id'];
    $tenantId = (int)$inv['tenant_id'];

    $token = WhatsAppService::generateInvoiceToken($invId, $tenantId);
    if (strlen($token) !== 32) {
        throw new \Exception("Generated token length should be 32 chars, got: " . strlen($token));
    }

    // Valid check
    if (!WhatsAppService::verifyInvoiceToken($invId, $tenantId, $token)) {
        throw new \Exception("Token verification failed for legitimate invoice and token");
    }

    // Tampered token check
    if (WhatsAppService::verifyInvoiceToken($invId, $tenantId, $token . 'tampered')) {
        throw new \Exception("Security check failed: Tampered token should be rejected");
    }

    // Tampered invoice ID check
    if (WhatsAppService::verifyInvoiceToken($invId + 999, $tenantId, $token)) {
        throw new \Exception("Security check failed: Token should not match a different invoice ID");
    }

    // Public URL format check (must never leak /api/index.php even when called via /api/index.php)
    $prevScript = $_SERVER['SCRIPT_NAME'] ?? null;
    $_SERVER['SCRIPT_NAME'] = '/api/index.php';
    try {
        $publicUrl = WhatsAppService::getPublicPdfUrl($invId, $tenantId);
        if (!str_contains($publicUrl, "/bill/{$invId}/pdf?token={$token}") || str_contains($publicUrl, '/api/')) {
            throw new \Exception("Public PDF URL is malformed or leaked /api/: {$publicUrl}");
        }
    } finally {
        if ($prevScript === null) {
            unset($_SERVER['SCRIPT_NAME']);
        } else {
            $_SERVER['SCRIPT_NAME'] = $prevScript;
        }
    }
}, $passed, $failed);

// TEST 8: Public Bill REST API
runTest("Public Bill REST API (GET /api/public/invoices/{id})", function() use ($db) {
    $inv = $db->fetchOne("SELECT id, tenant_id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    $invId = (int)$inv['id'];
    $tenantId = (int)$inv['tenant_id'];
    $validToken = WhatsAppService::generateInvoiceToken($invId, $tenantId);

    // Call API internally
    $resValid = \App\Core\ApiClient::get("/api/public/invoices/{$invId}", ['token' => $validToken]);
    if (!$resValid['success'] || empty($resValid['data']['invoice']['id'])) {
        throw new \Exception("Public bill API failed with valid token: " . json_encode($resValid));
    }

    // Call API with invalid token -> should fail with 403
    $resInvalid = \App\Core\ApiClient::get("/api/public/invoices/{$invId}", ['token' => 'invalid_random_token_12345678901']);
    if ($resInvalid['success']) {
        throw new \Exception("Public bill API should have rejected invalid token, but succeeded");
    }
}, $passed, $failed);

// TEST 9: Immediate Single Invoice Dispatch Reusing Cron Engine
runTest("Immediate Single Invoice Dispatch (sendSingleInvoiceNow)", function() use ($db, $service) {
    $inv = $db->fetchOne("SELECT id FROM invoices WHERE tenant_id = 1 ORDER BY id ASC LIMIT 1");
    if (!$inv) {
        throw new \Exception("No invoice found for tenant 1");
    }
    $invId = (int)$inv['id'];

    // Clean prior messages for this invoice
    $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ?", [$invId]);

    // Dispatch directly using single send method
    $result = $service->sendSingleInvoiceNow(1, $invId);

    if (!$result['success']) {
        throw new \Exception("sendSingleInvoiceNow failed: " . ($result['error'] ?? 'Unknown error'));
    }

    // Verify row status in database
    $status = $service->getInvoiceMessageStatus(1, $invId);
    if (!$status) {
        throw new \Exception("getInvoiceMessageStatus returned null");
    }
    if ($status['status'] !== 'sent') {
        throw new \Exception("Expected status 'sent', got: " . $status['status']);
    }
    if (empty($status['provider_message_id'])) {
        throw new \Exception("Missing provider_message_id in single send record");
    }
}, $passed, $failed);

// TEST 10: Single Invoice Dispatch with Meta Cloud API (Missing Credentials Guard)
runTest("Meta Cloud API Provider Credential Guard", function() use ($db, $service) {
    $inv = $db->fetchOne("SELECT id FROM invoices WHERE tenant_id = 1 ORDER BY id ASC LIMIT 1");
    $invId = (int)$inv['id'];

    // Clear tenant settings & env WhatsApp tokens temporarily to test validation without hitting live Meta API
    $db->execute("UPDATE tenant_settings SET whatsapp_api_token = NULL, whatsapp_phone_number_id = NULL WHERE tenant_id = 1");
    $prevTok = $_ENV['WHATSAPP_CLOUD_API_TOKEN'] ?? null;
    $prevPid = $_ENV['WHATSAPP_PHONE_NUMBER_ID'] ?? null;
    $_ENV['WHATSAPP_CLOUD_API_TOKEN'] = '';
    $_ENV['WHATSAPP_PHONE_NUMBER_ID'] = '';

    try {
        // Clean prior message
        $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ?", [$invId]);

        // Attempt to force meta_cloud provider dispatch
        $result = $service->sendSingleInvoiceNow(1, $invId, 'meta_cloud');

        if ($result['success'] !== false) {
            throw new \Exception("Expected meta_cloud dispatch to fail with missing credentials, but succeeded");
        }
        if (!str_contains($result['error'] ?? '', 'Meta Cloud API credentials missing')) {
            throw new \Exception("Unexpected error message: " . ($result['error'] ?? 'none'));
        }

        // Verify database row logged error and status is pending (for retry) or failed
        $status = $service->getInvoiceMessageStatus(1, $invId);
        if (!in_array($status['status'], ['pending', 'failed'], true)) {
            throw new \Exception("Expected message status 'pending' or 'failed', got: " . $status['status']);
        }
        if (!str_contains($status['error_message'] ?? '', 'credentials missing')) {
            throw new \Exception("Error message not recorded in database: " . ($status['error_message'] ?? 'none'));
        }
    } finally {
        if ($prevTok === null) unset($_ENV['WHATSAPP_CLOUD_API_TOKEN']); else $_ENV['WHATSAPP_CLOUD_API_TOKEN'] = $prevTok;
        if ($prevPid === null) unset($_ENV['WHATSAPP_PHONE_NUMBER_ID']); else $_ENV['WHATSAPP_PHONE_NUMBER_ID'] = $prevPid;
    }
}, $passed, $failed);

// TEST 11: Single Invoice Send REST API (POST /api/invoices/{id}/send-whatsapp)
runTest("Single Invoice Send REST API (POST /api/invoices/{id}/send-whatsapp)", function() use ($db) {
    $inv = $db->fetchOne("SELECT id FROM invoices WHERE tenant_id = 1 ORDER BY id ASC LIMIT 1");
    $invId = (int)$inv['id'];

    // Create a valid Bearer token for tenant 1
    $plainToken = 'test_token_' . bin2hex(random_bytes(16));
    $tokenHash = hash('sha256', $plainToken);
    $db->execute(
        "INSERT INTO api_tokens (tenant_id, token_hash, token_type, name, expires_at)
         VALUES (1, ?, 'tenant', 'PHPUnit Runner', DATE_ADD(NOW(), INTERVAL 1 DAY))",
        [$tokenHash]
    );

    // Also populate session context
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $_SESSION['tenant'] = [
        'id' => 1,
        'role' => 'admin',
        'business_name' => 'Krishna Pure Milk Dairy',
        'status' => 'active',
    ];

    // 1. Verify direct send-whatsapp is rejected when whatsapp_provider is not 'meta_cloud'
    $blockedRes = \App\Core\ApiClient::post("/api/invoices/{$invId}/send-whatsapp", ['provider' => 'meta_cloud'], $plainToken);
    if ($blockedRes['success']) {
        throw new \Exception("Expected API single send to be rejected when whatsapp_provider is 'browser', but succeeded");
    }

    // 2. Enable meta_cloud in settings and verify API dispatch proceeds
    $db->execute("UPDATE tenant_settings SET whatsapp_provider = 'meta_cloud' WHERE tenant_id = 1");
    try {
        $res = \App\Core\ApiClient::post("/api/invoices/{$invId}/send-whatsapp", ['provider' => 'browser'], $plainToken);

        if (!$res['success']) {
            throw new \Exception("API single send failed: " . json_encode($res));
        }
        if (empty($res['data']['message_id'])) {
            throw new \Exception("API response missing message_id");
        }
    } finally {
        $db->execute("UPDATE tenant_settings SET whatsapp_provider = 'browser' WHERE tenant_id = 1");
    }
}, $passed, $failed);

// TEST 12: WhatsApp Gateway Settings API (POST /api/settings/whatsapp)
runTest("WhatsApp Gateway Settings API (POST /api/settings/whatsapp)", function() use ($db) {
    $plainToken = 'test_token_settings_' . bin2hex(random_bytes(16));
    $tokenHash = hash('sha256', $plainToken);
    $db->execute(
        "INSERT INTO api_tokens (tenant_id, token_hash, token_type, name, expires_at)
         VALUES (1, ?, 'tenant', 'PHPUnit Runner', DATE_ADD(NOW(), INTERVAL 1 DAY))",
        [$tokenHash]
    );

    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $_SESSION['tenant'] = [
        'id' => 1,
        'role' => 'admin',
        'business_name' => 'Krishna Pure Milk Dairy',
        'status' => 'active',
    ];

    $payload = [
        'whatsapp_provider' => 'meta_cloud',
        'whatsapp_phone_number_id' => '109876543210987',
        'whatsapp_api_token' => 'EAAG_TEST_TOKEN_12345',
    ];

    $res = \App\Core\ApiClient::post("/api/settings/whatsapp", $payload, $plainToken);
    if (!$res['success']) {
        throw new \Exception("WhatsApp settings update failed: " . json_encode($res));
    }

    // Verify in database
    $row = $db->fetchOne("SELECT whatsapp_provider, whatsapp_phone_number_id FROM tenant_settings WHERE tenant_id = 1");
    if ($row['whatsapp_provider'] !== 'meta_cloud' || $row['whatsapp_phone_number_id'] !== '109876543210987') {
        throw new \Exception("Database row not updated properly: " . json_encode($row));
    }
}, $passed, $failed);

// TEST 13: Process Queue Dry-Run & Browser Mode Dispatch
runTest("Process Queue Dry-Run & Browser Mode Dispatch", function() use ($db, $service) {
    $db->execute("UPDATE tenant_settings SET whatsapp_provider = 'browser', whatsapp_api_token = NULL, whatsapp_phone_number_id = NULL WHERE tenant_id = 1");
    $inv = $db->fetchOne("SELECT id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    if (!$inv) {
        throw new \Exception("No invoice found for queue test");
    }
    $invId = (int)$inv['id'];
    $enq = $service->enqueueInvoices(1, [$invId]);
    if ($enq['enqueued_count'] < 1) {
        throw new \Exception("enqueueInvoices failed in processQueue test");
    }
    $msgRow = $db->fetchOne("SELECT id FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ? ORDER BY id DESC LIMIT 1", [$invId]);
    $msgId = (int)$msgRow['id'];

    try {
        $dry = $service->processQueue(10, 1, true);
        if ($dry['processed'] < 1 || empty($dry['details'])) {
            throw new \Exception("processQueue dry-run returned empty");
        }
        $live = $service->processQueue(10, 1, false);
        if ($live['processed'] < 1 || $live['sent'] < 1) {
            throw new \Exception("processQueue live browser dispatch failed: " . json_encode($live));
        }
    } finally {
        $db->execute("DELETE FROM whatsapp_messages WHERE id = ?", [$msgId]);
    }
}, $passed, $failed);

// TEST 14: MailService Full SMTP Handshake & Driver Fallback (Mock Local SMTP Server)
runTest("MailService Full SMTP Handshake & Fallback Drivers", function () {
    $mail = new \App\Services\MailService();
    $savedEnv = [];
    foreach (['MAIL_DRIVER', 'SMTP_HOST', 'SMTP_PORT', 'SMTP_ENCRYPTION', 'SMTP_USERNAME', 'SMTP_PASSWORD'] as $k) {
        $savedEnv[$k] = $_ENV[$k] ?? null;
    }

    try {
        // 1. Unconfigured SMTP -> skipped
        $_ENV['MAIL_DRIVER'] = 'smtp';
        $_ENV['SMTP_HOST'] = '';
        $_ENV['SMTP_USERNAME'] = '';
        $_ENV['SMTP_PASSWORD'] = '';
        $skipRes = $mail->send('user@example.com', 'User', 'Subj', '<p>Hi</p>');
        if ($skipRes['status'] !== 'skipped') {
            throw new \Exception("Expected skipped when SMTP unconfigured");
        }

        // 2. Native mail() driver branch (returns bool depending on local MTA)
        $_ENV['MAIL_DRIVER'] = 'mail';
        $mailRes = @$mail->send('user@example.com', 'User', 'Subj', '<p>Hi</p>');
        if (!isset($mailRes['status'])) {
            throw new \Exception("Expected status from mail driver");
        }

        // 3. Spin up tiny ephemeral local SMTP server to cover full SMTP protocol
        $smtpScript = <<<'PHP'
$srv = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
if (!$srv) exit(1);
$addr = stream_socket_get_name($srv, false);
echo $addr . "\n";
fflush(STDOUT);
$conn = @stream_socket_accept($srv, 5);
if (!$conn) exit(1);
fwrite($conn, "220 localhost ESMTP\r\n");
$inData = false;
while (($line = fgets($conn, 1024)) !== false) {
    $t = trim($line);
    if ($inData) {
        if ($t === '.') {
            $inData = false;
            fwrite($conn, "250 2.0.0 Ok\r\n");
        }
        continue;
    }
    if (stripos($t, 'EHLO') === 0) fwrite($conn, "250-localhost\r\n250 AUTH LOGIN\r\n");
    elseif (stripos($t, 'AUTH LOGIN') === 0) {
        fwrite($conn, "334 VXNlcm5hbWU6\r\n");
        fgets($conn, 1024);
        fwrite($conn, "334 UGFzc3dvcmQ6\r\n");
        fgets($conn, 1024);
        fwrite($conn, "235 2.7.0 Authentication successful\r\n");
    }
    elseif (stripos($t, 'MAIL FROM') === 0 || stripos($t, 'RCPT TO') === 0) fwrite($conn, "250 2.1.0 Ok\r\n");
    elseif (stripos($t, 'DATA') === 0) { $inData = true; fwrite($conn, "354 End data with <CR><LF>.<CR><LF>\r\n"); }
    elseif (stripos($t, 'QUIT') === 0) { fwrite($conn, "221 2.0.0 Bye\r\n"); break; }
    else fwrite($conn, "250 Ok\r\n");
}
fclose($conn);
fclose($srv);
PHP;
        $tmpScript = tempnam(sys_get_temp_dir(), 'db_smtp_');
        file_put_contents($tmpScript, "<?php\n" . $smtpScript);
        $proc = proc_open('/usr/bin/php8.4 ' . escapeshellarg($tmpScript), [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        $boundAddr = trim((string)fgets($pipes[1], 128));
        $port = (int)explode(':', $boundAddr)[1];

        $_ENV['MAIL_DRIVER'] = 'smtp';
        $_ENV['SMTP_HOST'] = '127.0.0.1';
        $_ENV['SMTP_PORT'] = (string)$port;
        $_ENV['SMTP_ENCRYPTION'] = 'none';
        $_ENV['SMTP_USERNAME'] = 'smtpuser';
        $_ENV['SMTP_PASSWORD'] = 'smtppass';

        $smtpRes = $mail->send('user@example.com', 'User', 'Tax Invoice', '<p>Invoice</p>', [
            ['filename' => 'inv.pdf', 'content' => '%PDF-1.4', 'mime' => 'application/pdf'],
        ]);
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($tmpScript);

        if (!$smtpRes['success']) {
            throw new \Exception("Mock SMTP send failed: " . json_encode($smtpRes));
        }

        // 4. Test SMTP protocol error responses (greeting, EHLO, STARTTLS, AUTH, USER, PASS, MAIL FROM, RCPT TO, DATA, BODY)
        $errModes = ['greet', 'ehlo', 'starttls', 'auth', 'user', 'pass', 'mail', 'rcpt', 'data', 'body'];
        $errScript = <<<'PHP'
$srv = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
if (!$srv) exit(1);
echo stream_socket_get_name($srv, false) . "\n";
fflush(STDOUT);
$modes = ['greet', 'ehlo', 'starttls', 'auth', 'user', 'pass', 'mail', 'rcpt', 'data', 'body'];
foreach ($modes as $mode) {
    $conn = @stream_socket_accept($srv, 5);
    if (!$conn) break;
    if ($mode === 'greet') { fwrite($conn, "500 Bad greeting\r\n"); fclose($conn); continue; }
    fwrite($conn, "220 localhost\r\n");
    $inData = false;
    while (($line = fgets($conn, 1024)) !== false) {
        $t = trim($line);
        if ($inData) {
            if ($t === '.') {
                fwrite($conn, $mode === 'body' ? "500 Reject\r\n" : "250 Ok\r\n");
                break;
            }
            continue;
        }
        if (stripos($t, 'EHLO') === 0) fwrite($conn, $mode === 'ehlo' ? "500 Bad EHLO\r\n" : "250 Ok\r\n");
        elseif (stripos($t, 'STARTTLS') === 0) fwrite($conn, "500 No TLS\r\n");
        elseif (stripos($t, 'AUTH LOGIN') === 0) {
            if ($mode === 'auth') { fwrite($conn, "500 No Auth\r\n"); break; }
            fwrite($conn, "334 U\r\n");
            fgets($conn, 1024);
            if ($mode === 'user') { fwrite($conn, "500 Bad user\r\n"); break; }
            fwrite($conn, "334 P\r\n");
            fgets($conn, 1024);
            if ($mode === 'pass') { fwrite($conn, "535 Bad pass\r\n"); break; }
            fwrite($conn, "235 Ok\r\n");
        }
        elseif (stripos($t, 'MAIL FROM') === 0) fwrite($conn, $mode === 'mail' ? "500 Bad mail\r\n" : "250 Ok\r\n");
        elseif (stripos($t, 'RCPT TO') === 0) fwrite($conn, $mode === 'rcpt' ? "500 Bad rcpt\r\n" : "250 Ok\r\n");
        elseif (stripos($t, 'DATA') === 0) {
            if ($mode === 'data') { fwrite($conn, "500 Bad data\r\n"); break; }
            $inData = true;
            fwrite($conn, "354 Go\r\n");
        }
        elseif (stripos($t, 'QUIT') === 0) { fwrite($conn, "221 Bye\r\n"); break; }
        else fwrite($conn, "250 Ok\r\n");
    }
    fclose($conn);
}
fclose($srv);
PHP;
        $tmpErrScript = tempnam(sys_get_temp_dir(), 'db_smtperr_');
        file_put_contents($tmpErrScript, "<?php\n" . $errScript);
        $proc2 = proc_open('/usr/bin/php8.4 ' . escapeshellarg($tmpErrScript), [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes2);
        $errPort = (int)explode(':', trim((string)fgets($pipes2[1], 128)))[1];
        $_ENV['SMTP_PORT'] = (string)$errPort;
        foreach ($errModes as $m) {
            $_ENV['SMTP_ENCRYPTION'] = ($m === 'starttls') ? 'tls' : 'none';
            $rErr = $mail->send('user@example.com', 'User', 'Subj', '<p>Hi</p>');
            if ($rErr['success'] !== false) {
                throw new \Exception("Expected SMTP failure in mode {$m}");
            }
        }
        fclose($pipes2[0]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        proc_close($proc2);
        @unlink($tmpErrScript);
    } finally {
        foreach ($savedEnv as $k => $v) {
            if ($v === null) {
                unset($_ENV[$k]);
            } else {
                $_ENV[$k] = $v;
            }
        }
    }
}, $passed, $failed);

// TEST 15: WhatsAppService Webhook Dispatch, Failure Retry & Subscription Invoice Webhook
runTest("WhatsAppService Webhook Dispatch, Failure Retry & Subscription Notification", function () use ($db, $service) {
    // 1. Edge cases: empty enqueue, empty phone customer, unknown msg id, unknown invoice id, empty buyer_phone, partial format
    $emptyEnq = $service->enqueueInvoices(1, []);
    $badMsg = $service->processSingleMessage(9999999);
    $badInv = $service->sendSingleInvoiceNow(1, 9999999);
    $noPhoneSub = $service->sendSubscriptionInvoiceNotification(['buyer_phone' => ''], 'http://localhost/x.pdf');
    if ($emptyEnq['enqueued_count'] !== 0 || $badMsg['success'] !== false || $badInv['success'] !== false || $noPhoneSub['status'] !== 'failed') {
        throw new \Exception("WhatsAppService edge guard failed");
    }

    // Customer with invalid/empty phone during enqueueInvoices -> skippedCount++
    $rt1 = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = 1 LIMIT 1");
    $db->execute("INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status) VALUES (1, ?, 'NoPhone WA', 'abc', 'cow', 'active')", [(int)$rt1['id']]);
    $npCid = (int)$db->lastInsertId();
    $db->execute("INSERT INTO invoices (tenant_id, customer_id, billing_month, billing_year, total_units, milk_subtotal, additional_charges_total, tax_amount, previous_balance, final_amount, payment_status) VALUES (1, ?, 1, 2024, 1, 60, 0, 0, 0, 60, 'unpaid')", [$npCid]);
    $npInvId = (int)$db->lastInsertId();
    $enqSkip = $service->enqueueInvoices(1, [$npInvId]);
    $db->execute("DELETE FROM invoices WHERE id = ?", [$npInvId]);
    $db->execute("DELETE FROM customers WHERE id = ?", [$npCid]);
    if ($enqSkip['skipped_count'] < 1) {
        throw new \Exception("Expected skipped_count >= 1 for non-digit phone");
    }

    $fmtPartial = $service->formatInvoiceMessage([
        'id' => 1,
        'billing_month' => 11,
        'billing_year' => 2026,
        'customer_name' => 'Test',
        'total_units' => 10,
        'final_amount' => 700,
        'previous_balance' => 100,
        'paid_amount' => 200,
        'balance_due' => 500,
        'payment_status' => 'partial',
    ], ['business_name' => 'Dairy'], ['upi_id' => 'd@upi']);
    if (!str_contains($fmtPartial, 'Partially Paid') || !str_contains($fmtPartial, 'Previous Outstanding')) {
        throw new \Exception("formatInvoiceMessage partial/previous_balance failed");
    }

    // 2. Missing webhook URL failure path
    $prevWh = $_ENV['WHATSAPP_WEBHOOK_URL'] ?? null;
    $prevToken = $_ENV['WHATSAPP_CLOUD_API_TOKEN'] ?? null;
    $prevPhoneId = $_ENV['WHATSAPP_PHONE_NUMBER_ID'] ?? null;
    $inv = $db->fetchOne("SELECT id FROM invoices WHERE tenant_id = 1 LIMIT 1");
    $invId = (int)$inv['id'];

    $createdMsgIds = [];
    try {
        $_ENV['WHATSAPP_WEBHOOK_URL'] = '';
        $_ENV['WHATSAPP_CLOUD_API_TOKEN'] = '';
        $_ENV['WHATSAPP_PHONE_NUMBER_ID'] = '';

        // Enqueue fresh message and test missing webhook URL failure + meta_cloud missing creds failure
        $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ? AND status IN ('pending','processing')", [$invId]);
        $enq = $service->enqueueInvoices(1, [$invId]);
        $mid = (int)$enq['message_ids'][0];
        $createdMsgIds[] = $mid;

        $whFail = $service->processSingleMessage($mid, 'custom_webhook');
        if ($whFail['success'] !== false) {
            throw new \Exception("Expected webhook fail without URL");
        }
        $metaFail = $service->processSingleMessage($mid, 'meta_cloud');
        if ($metaFail['success'] !== false) {
            throw new \Exception("Expected meta_cloud fail without credentials");
        }

        $db->execute("UPDATE whatsapp_messages SET attempts = max_attempts - 1 WHERE id = ?", [$mid]);
        $whFailMax = $service->processSingleMessage($mid, 'custom_webhook');
        if ($whFailMax['status'] !== 'failed') {
            throw new \Exception("Expected failed status at max_attempts");
        }
        $latestStatus = $service->getInvoiceMessageStatus(1, $invId);
        if (!$latestStatus || $latestStatus['status'] !== 'failed') {
            throw new \Exception("getInvoiceMessageStatus mismatch");
        }

        // processQueue with failing provider -> hits failedCount++ & details[]
        $db->execute("UPDATE whatsapp_messages SET status = 'pending', attempts = 0 WHERE id = ?", [$mid]);
        $db->execute("UPDATE tenant_settings SET whatsapp_provider = 'custom_webhook' WHERE tenant_id = 1");
        $qFail = $service->processQueue(5, 1, false);
        $db->execute("UPDATE tenant_settings SET whatsapp_provider = 'browser' WHERE tenant_id = 1");
        if ($qFail['failed'] < 1) {
            throw new \Exception("Expected processQueue failure count >= 1");
        }

        // sendSingleInvoiceNow on a 'failed' message -> resets attempts=0 and sends cleanly
        $db->execute("UPDATE whatsapp_messages SET status = 'failed', attempts = max_attempts WHERE id = ?", [$mid]);
        $resetSend = $service->sendSingleInvoiceNow(1, $invId, 'browser');
        if (!$resetSend['success']) {
            throw new \Exception("sendSingleInvoiceNow reset failed");
        }

        // sendViaWebhook curl connection error (unreachable localhost port)
        $_ENV['WHATSAPP_WEBHOOK_URL'] = 'http://127.0.0.1:59998/hook';
        $curlFail = $service->processSingleMessage($mid, 'custom_webhook');
        if ($curlFail['success'] !== false) {
            throw new \Exception("Expected curl failure on closed port");
        }

        // 3. Spin up tiny local HTTP webhook server returning 200 OK
        $httpScript = <<<'PHP'
$srv = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
if (!$srv) exit(1);
echo stream_socket_get_name($srv, false) . "\n";
fflush(STDOUT);
for ($i = 0; $i < 2; $i++) {
    $conn = @stream_socket_accept($srv, 5);
    if (!$conn) break;
    $req = '';
    while (($line = fgets($conn, 4096)) !== false) {
        $req .= $line;
        if (trim($line) === '') break;
    }
    $body = json_encode(['ok' => true]);
    fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    fclose($conn);
}
fclose($srv);
PHP;
        $tmpHttp = tempnam(sys_get_temp_dir(), 'db_http_');
        file_put_contents($tmpHttp, "<?php\n" . $httpScript);
        $proc = proc_open('/usr/bin/php8.4 ' . escapeshellarg($tmpHttp), [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        $boundAddr = trim((string)fgets($pipes[1], 128));
        $_ENV['WHATSAPP_WEBHOOK_URL'] = "http://{$boundAddr}/webhook";

        $whOk = $service->sendSingleInvoiceNow(1, $invId, 'custom_webhook');
        if (!$whOk['success']) {
            throw new \Exception("Local webhook sendSingleInvoiceNow failed: " . json_encode($whOk));
        }

        $subNotif = $service->sendSubscriptionInvoiceNotification([
            'id' => 1,
            'buyer_phone' => '9876543210',
            'buyer_business_name' => 'Krishna Dairy',
            'invoice_number' => 'DB-INV-1',
            'plan_name' => 'Starter',
            'billing_cycle' => 'monthly',
            'base_amount' => 200,
            'gst_percentage' => 18,
            'gst_amount' => 36,
            'total_amount' => 236,
            'period_start' => '2026-12-01',
            'period_end' => '2027-01-01',
            'customer_limit' => 100,
        ], 'http://localhost/doodhbee/sub/1/pdf');
        if (empty($subNotif['whatsapp_url'])) {
            throw new \Exception("Subscription notification missing whatsapp_url: " . json_encode($subNotif));
        }

        // Also test SubscriptionInvoiceService::dispatchNotifications (renders PDF attachment when DOODHBEE_TEST_RUNNER is not set)
        $subInvRow = $db->fetchOne("SELECT id FROM subscription_invoices WHERE tenant_id = 1 ORDER BY id DESC LIMIT 1");
        if ($subInvRow) {
            $subInvSvc = new \App\Services\SubscriptionInvoiceService($db);
            $subInvSvc->dispatchNotifications((int)$subInvRow['id']);
        }

        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($tmpHttp);
    } finally {
        if ($prevWh === null) unset($_ENV['WHATSAPP_WEBHOOK_URL']); else $_ENV['WHATSAPP_WEBHOOK_URL'] = $prevWh;
        if ($prevToken === null) unset($_ENV['WHATSAPP_CLOUD_API_TOKEN']); else $_ENV['WHATSAPP_CLOUD_API_TOKEN'] = $prevToken;
        if ($prevPhoneId === null) unset($_ENV['WHATSAPP_PHONE_NUMBER_ID']); else $_ENV['WHATSAPP_PHONE_NUMBER_ID'] = $prevPhoneId;
        foreach ($createdMsgIds as $id) {
            $db->execute("DELETE FROM whatsapp_messages WHERE id = ?", [$id]);
        }
        $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 MINUTE)", [$invId]);
    }
}, $passed, $failed);

// TEST 16: Token Encryption, Decryption, Masking & Plaintext Fallback
runTest("Token Encryption (AES-256-GCM), Masking & Legacy Plaintext Fallback", function () {
    $plain = 'EAAG_SUPER_SECRET_TOKEN_XYZ_987654321';
    $enc = \App\Services\MetaEmbeddedSignupService::encryptToken($plain);
    if (!str_starts_with($enc, 'enc:v1:') || str_contains($enc, $plain)) {
        throw new \Exception("Token encryption did not produce expected encrypted envelope");
    }

    $dec = \App\Services\MetaEmbeddedSignupService::decryptToken($enc, 1);
    if ($dec !== $plain) {
        throw new \Exception("Decrypted token mismatch: expected '{$plain}', got '{$dec}'");
    }

    // Legacy plaintext fallback when whatsapp_token_encrypted = 0
    $legacy = \App\Services\MetaEmbeddedSignupService::decryptToken('EAAG_LEGACY_PLAIN', 0);
    if ($legacy !== 'EAAG_LEGACY_PLAIN') {
        throw new \Exception("Legacy plaintext fallback failed");
    }

    // Tampered ciphertext must throw
    $tampered = substr($enc, 0, -4) . 'AAAA';
    $threw = false;
    try {
        \App\Services\MetaEmbeddedSignupService::decryptToken($tampered, 1);
    } catch (\Throwable $e) {
        $threw = true;
    }
    if (!$threw) {
        throw new \Exception("Tampered ciphertext did not fail decryption");
    }

    $masked = \App\Services\MetaEmbeddedSignupService::maskToken($plain);
    if ($masked !== 'EAAG••••••••4321') {
        throw new \Exception("Unexpected masked token output: " . (string)$masked);
    }
}, $passed, $failed);

// TEST 17: Token Masking in GET /api/settings & Preservation on Partial Update
runTest("Settings API Token Masking & Partial Update Preservation", function () use ($db) {
    $plainToken = 'test_token_mask_' . bin2hex(random_bytes(16));
    $db->execute(
        "INSERT INTO api_tokens (tenant_id, token_hash, token_type, name, expires_at)
         VALUES (1, ?, 'tenant', 'PHPUnit Mask Runner', DATE_ADD(NOW(), INTERVAL 1 DAY))",
        [hash('sha256', $plainToken)]
    );

    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }
    $_SESSION['tenant'] = [
        'id' => 1,
        'role' => 'admin',
        'business_name' => 'Krishna Pure Milk Dairy',
        'status' => 'active',
    ];

    try {
        // 1. Save token via API (should store encrypted)
        $saveRes = \App\Core\ApiClient::post('/api/settings/whatsapp', [
            'whatsapp_provider' => 'meta_cloud',
            'whatsapp_phone_number_id' => '112233445566778',
            'whatsapp_api_token' => 'EAAG_MASKED_TEST_TOKEN_9988',
            'whatsapp_template_name' => 'doodhbee_monthly_bill',
            'whatsapp_template_lang' => 'en',
        ], $plainToken);
        if (!$saveRes['success']) {
            throw new \Exception("Failed to save WhatsApp settings: " . json_encode($saveRes));
        }

        $dbRow = $db->fetchOne("SELECT whatsapp_api_token, whatsapp_token_encrypted FROM tenant_settings WHERE tenant_id = 1");
        if ((int)$dbRow['whatsapp_token_encrypted'] !== 1 || !str_starts_with((string)$dbRow['whatsapp_api_token'], 'enc:v1:')) {
            throw new \Exception("Saved manual token was not encrypted at rest");
        }

        // 2. GET /api/settings must NOT expose raw whatsapp_api_token
        $getRes = \App\Core\ApiClient::get('/api/settings', [], $plainToken);
        if (!$getRes['success']) {
            throw new \Exception("GET /api/settings failed");
        }
        $s = $getRes['data']['settings'] ?? [];
        if (array_key_exists('whatsapp_api_token', $s)) {
            throw new \Exception("GET /api/settings leaked whatsapp_api_token key");
        }
        if (empty($s['whatsapp_has_token']) || ($s['whatsapp_token_preview'] ?? '') !== 'EAAG••••••••9988') {
            throw new \Exception("GET /api/settings token preview mismatch: " . json_encode($s));
        }
        $metaPub = $getRes['data']['meta_embedded_signup'] ?? [];
        if (array_key_exists('app_secret', $metaPub) || empty($metaPub['graph_version'])) {
            throw new \Exception("meta_embedded_signup public config malformed or leaked secret");
        }

        // 3. Submit updateWhatsApp with empty token -> must preserve existing encrypted token!
        $partialRes = \App\Core\ApiClient::post('/api/settings/whatsapp', [
            'whatsapp_provider' => 'meta_cloud',
            'whatsapp_phone_number_id' => '112233445566778',
            'whatsapp_api_token' => '',
        ], $plainToken);
        if (!$partialRes['success'] || empty($partialRes['data']['whatsapp_has_token'])) {
            throw new \Exception("Partial update cleared existing token instead of preserving it");
        }
        $afterDb = $db->fetchOne("SELECT whatsapp_api_token FROM tenant_settings WHERE tenant_id = 1");
        if ($afterDb['whatsapp_api_token'] !== $dbRow['whatsapp_api_token']) {
            throw new \Exception("Encrypted token changed unexpectedly on empty token submit");
        }
    } finally {
        $db->execute(
            "UPDATE tenant_settings SET whatsapp_provider = 'browser', whatsapp_api_token = NULL, whatsapp_token_encrypted = 0,
             whatsapp_phone_number_id = NULL, whatsapp_template_name = NULL, whatsapp_connection_status = 'disconnected' WHERE tenant_id = 1"
        );
    }
}, $passed, $failed);

// TEST 18: MetaEmbeddedSignupService Full Flow with Mocked Graph API
runTest("MetaEmbeddedSignupService Full Flow (Mocked Graph API)", function () use ($db) {
    $calls = [];
    $mockHttp = function (string $method, string $url, array $headers = [], array|string|null $body = null) use (&$calls): array {
        $calls[] = [$method, $url, $body];

        if ($method === 'GET' && str_contains($url, '/oauth/access_token')) {
            return ['status' => 200, 'body' => '', 'json' => ['access_token' => 'EAAG_EXCHANGED_WABA_TOKEN_777', 'token_type' => 'bearer'], 'error' => null];
        }
        if ($method === 'POST' && str_ends_with($url, '/subscribed_apps')) {
            return ['status' => 200, 'body' => '', 'json' => ['success' => true], 'error' => null];
        }
        if ($method === 'GET' && str_contains($url, '/998877665544332')) {
            return ['status' => 200, 'body' => '', 'json' => [
                'display_phone_number' => '+91 98765 43210',
                'verified_name' => 'Krishna Pure Dairy',
                'quality_rating' => 'GREEN',
                'code_verification_status' => 'VERIFIED',
            ], 'error' => null];
        }
        if ($method === 'POST' && str_ends_with($url, '/998877665544332/register')) {
            return ['status' => 200, 'body' => '', 'json' => ['success' => true], 'error' => null];
        }
        if ($method === 'GET' && str_contains($url, '/message_templates')) {
            // Return empty on initial check, APPROVED on subsequent sync check
            $isSync = count(array_filter($calls, fn($c) => str_contains($c[1], '/message_templates'))) > 1;
            if (!$isSync) {
                return ['status' => 200, 'body' => '', 'json' => ['data' => []], 'error' => null];
            }
            return ['status' => 200, 'body' => '', 'json' => ['data' => [[
                'name' => 'doodhbee_monthly_bill',
                'language' => 'en',
                'status' => 'APPROVED',
                'components' => [['type' => 'HEADER', 'format' => 'DOCUMENT']],
            ]]], 'error' => null];
        }
        if ($method === 'POST' && str_contains($url, '/uploads?')) {
            return ['status' => 200, 'body' => '', 'json' => ['id' => 'upload:session123'], 'error' => null];
        }
        if ($method === 'POST' && str_ends_with($url, '/upload:session123')) {
            return ['status' => 200, 'body' => '', 'json' => ['h' => '4::sampleHandle123'], 'error' => null];
        }
        if ($method === 'POST' && str_ends_with($url, '/message_templates')) {
            return ['status' => 200, 'body' => '', 'json' => ['id' => 'tpl_1', 'status' => 'PENDING'], 'error' => null];
        }
        if ($method === 'GET' && str_ends_with($url, '/subscribed_apps')) {
            return ['status' => 200, 'body' => '', 'json' => ['data' => [['whatsapp_business_api_data' => ['id' => '123']]]], 'error' => null];
        }
        if ($method === 'POST' && str_ends_with($url, '/998877665544332/messages')) {
            return ['status' => 200, 'body' => '', 'json' => ['messages' => [['id' => 'wamid.TEST_MSG_001']]], 'error' => null];
        }
        if ($method === 'DELETE' && str_ends_with($url, '/subscribed_apps')) {
            return ['status' => 200, 'body' => '', 'json' => ['success' => true], 'error' => null];
        }
        return ['status' => 404, 'body' => 'unmocked', 'json' => null, 'error' => "Unmocked {$method} {$url}"];
    };

    $prevAppId = $_ENV['META_APP_ID'] ?? null;
    $prevSecret = $_ENV['META_APP_SECRET'] ?? null;
    $prevCfg = $_ENV['META_EMBEDDED_SIGNUP_CONFIG_ID'] ?? null;
    $_ENV['META_APP_ID'] = '2373309000097759';
    $_ENV['META_APP_SECRET'] = 'e44332d0bf61ecfdf5369773c2b19fd0';
    $_ENV['META_EMBEDDED_SIGNUP_CONFIG_ID'] = '3143524932663630';

    try {
        $svc = new \App\Services\MetaEmbeddedSignupService($db, $mockHttp);
        $pub = $svc->getPublicConfig();
        if (!$pub['enabled'] || $pub['app_id'] !== '2373309000097759' || isset($pub['app_secret'])) {
            throw new \Exception("getPublicConfig failed: " . json_encode($pub));
        }

        // Validation guard
        $badCaught = false;
        try {
            $svc->completeSignup(1, ['code' => 'abc', 'waba_id' => 'not_numeric', 'phone_number_id' => '123']);
        } catch (\InvalidArgumentException $e) {
            $badCaught = true;
        }
        if (!$badCaught) {
            throw new \Exception("Expected InvalidArgumentException for non-numeric waba_id");
        }

        // Complete signup
        $res = $svc->completeSignup(1, [
            'code' => 'AQ_TEST_CODE_123',
            'waba_id' => '554433221100998',
            'phone_number_id' => '998877665544332',
            'business_id' => '776655443322110',
            'pin' => '123456',
        ]);
        if ($res['whatsapp_connection_status'] !== 'connected' || $res['whatsapp_verified_name'] !== 'Krishna Pure Dairy' || $res['whatsapp_template_name'] !== 'doodhbee_monthly_bill') {
            throw new \Exception("completeSignup returned unexpected result: " . json_encode($res));
        }

        // Verify encrypted token in DB
        $row = $db->fetchOne("SELECT * FROM tenant_settings WHERE tenant_id = 1");
        if ((int)$row['whatsapp_token_encrypted'] !== 1 || $row['whatsapp_waba_id'] !== '554433221100998' || $row['whatsapp_connection_type'] !== 'embedded_signup') {
            throw new \Exception("DB state mismatch after completeSignup: " . json_encode($row));
        }
        if (\App\Services\MetaEmbeddedSignupService::decryptToken($row['whatsapp_api_token'], 1) !== 'EAAG_EXCHANGED_WABA_TOKEN_777') {
            throw new \Exception("Stored token decryption mismatch");
        }

        // Sync status -> template becomes APPROVED
        $sync = $svc->syncConnectionStatus(1);
        if ($sync['whatsapp_template_status'] !== 'APPROVED' || $sync['webhook_subscribed'] !== true) {
            throw new \Exception("syncConnectionStatus failed: " . json_encode($sync));
        }

        // Send test message
        $testRes = $svc->sendTestMessage(1, '9876543210');
        if (!$testRes['success'] || $testRes['message_id'] !== 'wamid.TEST_MSG_001') {
            throw new \Exception("sendTestMessage failed: " . json_encode($testRes));
        }

        // Signed request verification for Meta data deletion
        $payloadB64 = rtrim(strtr(base64_encode(json_encode(['user_id' => 'meta_u_123'])), '+/', '-_'), '=');
        $sigB64 = rtrim(strtr(base64_encode(hash_hmac('sha256', $payloadB64, $_ENV['META_APP_SECRET'], true)), '+/', '-_'), '=');
        $verifiedData = $svc->verifyMetaSignedRequest("{$sigB64}.{$payloadB64}");
        if (!$verifiedData || ($verifiedData['user_id'] ?? '') !== 'meta_u_123') {
            throw new \Exception("verifyMetaSignedRequest failed");
        }
        if ($svc->verifyMetaSignedRequest("bad_sig.{$payloadB64}") !== null) {
            throw new \Exception("Tampered signed_request was not rejected");
        }

        // Disconnect
        $disc = $svc->disconnect(1);
        if ($disc['whatsapp_provider'] !== 'browser' || $disc['whatsapp_connection_status'] !== 'disconnected' || !$disc['remote_unsubscribed']) {
            throw new \Exception("disconnect failed: " . json_encode($disc));
        }
    } finally {
        if ($prevAppId === null) unset($_ENV['META_APP_ID']); else $_ENV['META_APP_ID'] = $prevAppId;
        if ($prevSecret === null) unset($_ENV['META_APP_SECRET']); else $_ENV['META_APP_SECRET'] = $prevSecret;
        if ($prevCfg === null) unset($_ENV['META_EMBEDDED_SIGNUP_CONFIG_ID']); else $_ENV['META_EMBEDDED_SIGNUP_CONFIG_ID'] = $prevCfg;
        $db->execute(
            "UPDATE tenant_settings SET whatsapp_provider = 'browser', whatsapp_api_token = NULL, whatsapp_token_encrypted = 0,
             whatsapp_phone_number_id = NULL, whatsapp_waba_id = NULL, whatsapp_meta_business_id = NULL,
             whatsapp_display_phone = NULL, whatsapp_verified_name = NULL, whatsapp_quality_rating = NULL,
             whatsapp_connection_type = 'manual', whatsapp_connection_status = 'disconnected', whatsapp_connected_at = NULL,
             whatsapp_template_name = NULL, whatsapp_template_status = NULL WHERE tenant_id = 1"
        );
    }
}, $passed, $failed);

// TEST 19: WhatsAppService Template vs Document Payload & Encrypted Token Dispatch
runTest("WhatsAppService Template vs Document Payload & Encrypted Token Dispatch", function () use ($db) {
    $capturedPayloads = [];
    $capturedAuth = null;
    $mockHttp = function (string $method, string $url, array $headers = [], array|string|null $body = null) use (&$capturedPayloads, &$capturedAuth): array {
        $capturedPayloads[] = $body;
        foreach ($headers as $h) {
            if (str_starts_with($h, 'Authorization: Bearer ')) {
                $capturedAuth = substr($h, 22);
            }
        }
        return [
            'status' => 200,
            'body' => '',
            'json' => ['messages' => [['id' => 'wamid.TPL_DISPATCH_01']]],
            'error' => null,
        ];
    };

    $svc = new WhatsAppService($db, $mockHttp);

    // 1. Document fallback payload when no template is configured
    $docPayload = $svc->buildMetaCloudPayload([
        'tenant_id' => 1,
        'invoice_id' => 101,
        'recipient_phone' => '919876543210',
        'recipient_name' => 'Rahul Sharma',
        'message_body' => 'Monthly bill ready',
    ]);
    if (($docPayload['type'] ?? '') !== 'document' || empty($docPayload['document']['link'])) {
        throw new \Exception("Expected document payload fallback, got: " . json_encode($docPayload));
    }

    // 2. Utility template payload when template is APPROVED
    $tplPayload = $svc->buildMetaCloudPayload([
        'tenant_id' => 1,
        'invoice_id' => 101,
        'recipient_phone' => '919876543210',
        'recipient_name' => "Rahul\nSharma",
        'billing_month' => 12,
        'billing_year' => 2026,
        'final_amount' => 1850.50,
        'upi_id' => 'krishna@oksbi',
        'whatsapp_template_name' => 'doodhbee_monthly_bill',
        'whatsapp_template_lang' => 'en',
        'whatsapp_template_status' => 'APPROVED',
        'whatsapp_template_header_type' => 'document',
    ]);
    if (($tplPayload['type'] ?? '') !== 'template' || ($tplPayload['template']['name'] ?? '') !== 'doodhbee_monthly_bill') {
        throw new \Exception("Expected template payload, got: " . json_encode($tplPayload));
    }
    $bodyText0 = $tplPayload['template']['components'][1]['parameters'][0]['text'] ?? '';
    if (str_contains($bodyText0, "\n")) {
        throw new \Exception("Template parameter should not contain newlines");
    }

    // 3. End-to-end sendSingleInvoiceNow decrypting encrypted token in tenant_settings
    $inv = $db->fetchOne("SELECT id FROM invoices WHERE tenant_id = 1 ORDER BY id ASC LIMIT 1");
    $invId = (int)$inv['id'];
    $plainSecretTok = 'EAAG_PLAIN_FOR_DISPATCH_TEST_42';
    $encTok = \App\Services\MetaEmbeddedSignupService::encryptToken($plainSecretTok);

    $db->execute(
        "UPDATE tenant_settings
         SET whatsapp_provider = 'meta_cloud',
             whatsapp_api_token = ?,
             whatsapp_token_encrypted = 1,
             whatsapp_phone_number_id = '998877665544332',
             whatsapp_template_name = 'doodhbee_monthly_bill',
             whatsapp_template_lang = 'en',
             whatsapp_template_status = 'APPROVED',
             whatsapp_template_header_type = 'document'
         WHERE tenant_id = 1",
        [$encTok]
    );
    $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ?", [$invId]);

    try {
        $sendRes = $svc->sendSingleInvoiceNow(1, $invId, 'meta_cloud');
        if (!$sendRes['success'] || ($sendRes['message_id'] ?? '') !== 'wamid.TPL_DISPATCH_01') {
            throw new \Exception("Mocked meta_cloud template dispatch failed: " . json_encode($sendRes));
        }
        if ($capturedAuth !== $plainSecretTok) {
            throw new \Exception("WhatsAppService did not decrypt token before sending Authorization header");
        }
        if (($capturedPayloads[0]['type'] ?? '') !== 'template') {
            throw new \Exception("Expected dispatched payload type 'template'");
        }
    } finally {
        $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id = ?", [$invId]);
        $db->execute(
            "UPDATE tenant_settings SET whatsapp_provider = 'browser', whatsapp_api_token = NULL, whatsapp_token_encrypted = 0,
             whatsapp_phone_number_id = NULL, whatsapp_template_name = NULL, whatsapp_template_status = NULL WHERE tenant_id = 1"
        );
    }
}, $passed, $failed);

// TEST 20: Multi-Tenant Webhook Routing, Signature Enforcement & Data Deletion
runTest("Multi-Tenant Webhook Routing, Quality/Template Updates & Signature Check", function () use ($db) {
    $inv = $db->fetchOne("SELECT id, customer_id FROM invoices WHERE tenant_id = 1 ORDER BY id ASC LIMIT 1");
    $invId = (int)$inv['id'];
    $custId = (int)$inv['customer_id'];

    $wabaId = '554433221100998';
    $phoneId = '998877665544332';
    $wamid = 'wamid.WEBHOOK_TEST_' . bin2hex(random_bytes(4));

    $db->execute(
        "UPDATE tenant_settings
         SET whatsapp_provider = 'meta_cloud',
             whatsapp_phone_number_id = ?,
             whatsapp_waba_id = ?,
             whatsapp_connection_status = 'connected',
             whatsapp_quality_rating = 'GREEN',
             whatsapp_template_name = 'doodhbee_monthly_bill',
             whatsapp_template_status = 'PENDING'
         WHERE tenant_id = 1",
        [$phoneId, $wabaId]
    );

    $db->execute(
        "INSERT INTO whatsapp_messages (tenant_id, invoice_id, customer_id, recipient_phone, recipient_name, message_body, status, provider, provider_message_id)
         VALUES (1, ?, ?, '919876543210', 'Webhook Customer', 'Test body', 'sent', 'meta_cloud', ?)",
        [$invId, $custId, $wamid]
    );
    $msgId = (int)$db->lastInsertId();

    $prevSecret = $_ENV['META_APP_SECRET'] ?? null;
    $prevSig = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? null;
    $secret = 'e44332d0bf61ecfdf5369773c2b19fd0';
    $_ENV['META_APP_SECRET'] = $secret;

    try {
        $webhookPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => $wabaId,
                'changes' => [
                    [
                        'field' => 'messages',
                        'value' => [
                            'metadata' => ['phone_number_id' => $phoneId],
                            'statuses' => [
                                ['id' => $wamid, 'status' => 'delivered', 'timestamp' => (string)time()],
                                ['id' => $wamid, 'status' => 'read', 'timestamp' => (string)(time() + 5)],
                            ],
                        ],
                    ],
                    [
                        'field' => 'phone_number_quality_update',
                        'value' => [
                            'metadata' => ['phone_number_id' => $phoneId],
                            'event' => 'YELLOW',
                        ],
                    ],
                    [
                        'field' => 'message_template_status_update',
                        'value' => [
                            'event' => 'APPROVED',
                            'message_template_name' => 'doodhbee_monthly_bill',
                        ],
                    ],
                ],
            ]],
        ];

        // 1. Invalid signature must be rejected (403)
        $_SERVER['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=invalid';
        $badSigRes = \App\Core\ApiClient::post('/api/webhooks/whatsapp', $webhookPayload);
        if ($badSigRes['status'] !== 403) {
            throw new \Exception("Expected 403 on invalid webhook signature, got: " . json_encode($badSigRes));
        }

        // 2. Valid signature updates message delivery/read timestamps, quality rating & template status
        $_SERVER['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', (string)json_encode($webhookPayload), $secret);
        $okRes = \App\Core\ApiClient::post('/api/webhooks/whatsapp', $webhookPayload);
        if (!$okRes['success'] || ($okRes['data']['status_updates'] ?? 0) !== 2 || ($okRes['data']['account_updates'] ?? 0) !== 2) {
            throw new \Exception("Webhook processing mismatch: " . json_encode($okRes));
        }

        $msgRow = $db->fetchOne("SELECT delivered_at, read_at FROM whatsapp_messages WHERE id = ?", [$msgId]);
        if (empty($msgRow['delivered_at']) || empty($msgRow['read_at'])) {
            throw new \Exception("delivered_at / read_at not updated by webhook: " . json_encode($msgRow));
        }

        $tsRow = $db->fetchOne("SELECT whatsapp_quality_rating, whatsapp_template_status FROM tenant_settings WHERE tenant_id = 1");
        if ($tsRow['whatsapp_quality_rating'] !== 'YELLOW' || $tsRow['whatsapp_template_status'] !== 'APPROVED') {
            throw new \Exception("Quality rating or template status not updated by webhook: " . json_encode($tsRow));
        }

        // 3. Account update DISABLED_UPDATE -> status 'error'
        $accPayload = [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'id' => $wabaId,
                'changes' => [[
                    'field' => 'account_update',
                    'value' => ['event' => 'DISABLED_UPDATE'],
                ]],
            ]],
        ];
        $_SERVER['HTTP_X_HUB_SIGNATURE_256'] = 'sha256=' . hash_hmac('sha256', (string)json_encode($accPayload), $secret);
        $accRes = \App\Core\ApiClient::post('/api/webhooks/whatsapp', $accPayload);
        if (!$accRes['success']) {
            throw new \Exception("account_update webhook failed");
        }
        $connStatus = $db->fetchValue("SELECT whatsapp_connection_status FROM tenant_settings WHERE tenant_id = 1");
        if ($connStatus !== 'error') {
            throw new \Exception("Expected whatsapp_connection_status='error', got: " . (string)$connStatus);
        }

        // 4. Data Deletion Callback endpoint
        $payloadB64 = rtrim(strtr(base64_encode(json_encode(['user_id' => 'fb_user_99'])), '+/', '-_'), '=');
        $sigB64 = rtrim(strtr(base64_encode(hash_hmac('sha256', $payloadB64, $secret, true)), '+/', '-_'), '=');
        $delRes = \App\Core\ApiClient::post('/api/webhooks/meta/data-deletion', ['signed_request' => "{$sigB64}.{$payloadB64}"]);
        if ($delRes['status'] !== 200 || empty($delRes['body']['confirmation_code']) || empty($delRes['body']['url'])) {
            throw new \Exception("Meta data deletion callback failed: " . json_encode($delRes));
        }
    } finally {
        if ($prevSecret === null) unset($_ENV['META_APP_SECRET']); else $_ENV['META_APP_SECRET'] = $prevSecret;
        if ($prevSig === null) unset($_SERVER['HTTP_X_HUB_SIGNATURE_256']); else $_SERVER['HTTP_X_HUB_SIGNATURE_256'] = $prevSig;
        $db->execute("DELETE FROM whatsapp_messages WHERE id = ?", [$msgId]);
        $db->execute(
            "UPDATE tenant_settings SET whatsapp_provider = 'browser', whatsapp_api_token = NULL, whatsapp_token_encrypted = 0,
             whatsapp_phone_number_id = NULL, whatsapp_waba_id = NULL, whatsapp_meta_business_id = NULL,
             whatsapp_display_phone = NULL, whatsapp_verified_name = NULL, whatsapp_quality_rating = NULL,
             whatsapp_connection_type = 'manual', whatsapp_connection_status = 'disconnected', whatsapp_connected_at = NULL,
             whatsapp_template_name = NULL, whatsapp_template_status = NULL WHERE tenant_id = 1"
        );
    }
}, $passed, $failed);

// TEST 21: Multi-Tenant Cron Queue Isolation & Zero Global .env Fallback
runTest("Multi-Tenant Cron Queue Isolation & Zero Global .env Fallback", function () use ($db) {
    $dispatches = [];
    $mockHttp = function (string $method, string $url, array $headers = [], array|string|null $body = null) use (&$dispatches): array {
        $auth = '';
        foreach ($headers as $h) {
            if (str_starts_with($h, 'Authorization: Bearer ')) {
                $auth = substr($h, 22);
            }
        }
        $dispatches[] = [
            'url' => $url,
            'token' => $auth,
            'to' => $body['to'] ?? '',
            'payload' => $body,
        ];
        return [
            'status' => 200,
            'body' => '',
            'json' => ['messages' => [['id' => 'wamid.MT_' . count($dispatches)]]],
            'error' => null,
        ];
    };

    $svc = new WhatsAppService($db, $mockHttp);

    // Ensure a second tenant exists (e.g. Radha Dairy tenant_id = 2) or create an isolated temp tenant
    $t2 = $db->fetchOne("SELECT id FROM tenants WHERE id != 1 LIMIT 1");
    $createdTempTenant = false;
    if ($t2) {
        $tenant2Id = (int)$t2['id'];
    } else {
        $db->execute(
            "INSERT INTO tenants (business_name, owner_name, phone, password_hash, status) VALUES ('Temp Dairy 2', 'Owner 2', '9999900002', 'hash', 'active')"
        );
        $tenant2Id = (int)$db->lastInsertId();
        $createdTempTenant = true;
    }

    // Ensure tenant 2 has a route, customer, and invoice
    $rt2 = $db->fetchOne("SELECT id FROM routes WHERE tenant_id = ? LIMIT 1", [$tenant2Id]);
    $createdRoute2 = false;
    if (!$rt2) {
        $db->execute("INSERT INTO routes (tenant_id, name, is_active) VALUES (?, 'Route T2', 1)", [$tenant2Id]);
        $route2Id = (int)$db->lastInsertId();
        $createdRoute2 = true;
    } else {
        $route2Id = (int)$rt2['id'];
    }

    $db->execute(
        "INSERT INTO customers (tenant_id, route_id, name, phone, milk_types, status) VALUES (?, ?, 'Tenant2 Customer', '9811122233', 'cow', 'active')",
        [$tenant2Id, $route2Id]
    );
    $cust2Id = (int)$db->lastInsertId();
    $db->execute(
        "INSERT INTO invoices (tenant_id, customer_id, billing_month, billing_year, total_units, milk_subtotal, additional_charges_total, tax_amount, previous_balance, final_amount, payment_status)
         VALUES (?, ?, 12, 2026, 20, 1200, 0, 0, 0, 1200, 'unpaid')",
        [$tenant2Id, $cust2Id]
    );
    $inv2Id = (int)$db->lastInsertId();

    $inv1 = $db->fetchOne("SELECT id FROM invoices WHERE tenant_id = 1 ORDER BY id ASC LIMIT 1");
    $inv1Id = (int)$inv1['id'];

    $t1Tok = 'EAAG_TENANT_ONE_SECRET_TOKEN';
    $t2Tok = 'EAAG_TENANT_TWO_SECRET_TOKEN';
    $t1PhoneId = '100000000000001';
    $t2PhoneId = '200000000000002';

    $prevT2Settings = $db->fetchOne("SELECT * FROM tenant_settings WHERE tenant_id = ?", [$tenant2Id]);
    $prevEnvTok = $_ENV['WHATSAPP_CLOUD_API_TOKEN'] ?? null;
    $prevEnvPid = $_ENV['WHATSAPP_PHONE_NUMBER_ID'] ?? null;
    // Populate global .env credentials to prove tenant cron NEVER leaks/falls back to global credentials
    $_ENV['WHATSAPP_CLOUD_API_TOKEN'] = 'EAAG_GLOBAL_PLATFORM_SHOULD_NOT_BE_USED';
    $_ENV['WHATSAPP_PHONE_NUMBER_ID'] = '999999999999999';

    try {
        $db->execute(
            "UPDATE tenant_settings SET whatsapp_provider = 'meta_cloud', whatsapp_api_token = ?, whatsapp_token_encrypted = 1,
             whatsapp_phone_number_id = ?, whatsapp_connection_status = 'connected', whatsapp_template_name = NULL WHERE tenant_id = 1",
            [\App\Services\MetaEmbeddedSignupService::encryptToken($t1Tok), $t1PhoneId]
        );
        if (!$prevT2Settings) {
            $db->execute(
                "INSERT INTO tenant_settings (tenant_id, whatsapp_provider, whatsapp_api_token, whatsapp_token_encrypted, whatsapp_phone_number_id, whatsapp_connection_status)
                 VALUES (?, 'meta_cloud', ?, 1, ?, 'connected')",
                [$tenant2Id, \App\Services\MetaEmbeddedSignupService::encryptToken($t2Tok), $t2PhoneId]
            );
        } else {
            $db->execute(
                "UPDATE tenant_settings SET whatsapp_provider = 'meta_cloud', whatsapp_api_token = ?, whatsapp_token_encrypted = 1,
                 whatsapp_phone_number_id = ?, whatsapp_connection_status = 'connected', whatsapp_template_name = NULL WHERE tenant_id = ?",
                [\App\Services\MetaEmbeddedSignupService::encryptToken($t2Tok), $t2PhoneId, $tenant2Id]
            );
        }

        $db->execute("DELETE FROM whatsapp_messages WHERE invoice_id IN (?, ?)", [$inv1Id, $inv2Id]);
        $enq1 = $svc->enqueueInvoices(1, [$inv1Id]);
        $enq2 = $svc->enqueueInvoices($tenant2Id, [$inv2Id]);
        if ($enq1['enqueued_count'] !== 1 || $enq2['enqueued_count'] !== 1) {
            throw new \Exception("Failed to enqueue messages for both tenants");
        }

        // 1. Run global cron (tenantId = null) across BOTH tenants
        $qRes = $svc->processQueue(50, null, false);
        if ($qRes['sent'] < 2 || count($dispatches) < 2) {
            throw new \Exception("Expected >= 2 multi-tenant dispatches, got: " . json_encode($qRes));
        }

        $t1Dispatch = null;
        $t2Dispatch = null;
        foreach ($dispatches as $d) {
            if (str_contains($d['url'], "/{$t1PhoneId}/messages")) {
                $t1Dispatch = $d;
            }
            if (str_contains($d['url'], "/{$t2PhoneId}/messages")) {
                $t2Dispatch = $d;
            }
            if (str_contains($d['url'], '/999999999999999/') || $d['token'] === 'EAAG_GLOBAL_PLATFORM_SHOULD_NOT_BE_USED') {
                throw new \Exception("Global .env credentials leaked into tenant dispatch!");
            }
        }

        if (!$t1Dispatch || $t1Dispatch['token'] !== $t1Tok) {
            throw new \Exception("Tenant 1 dispatch used wrong phoneId or token: " . json_encode($t1Dispatch));
        }
        if (!$t2Dispatch || $t2Dispatch['token'] !== $t2Tok || $t2Dispatch['to'] !== '919811122233') {
            throw new \Exception("Tenant 2 dispatch used wrong phoneId/token/recipient: " . json_encode($t2Dispatch));
        }
        if ($t1Dispatch['to'] === $t2Dispatch['to'] && $t1Dispatch['to'] !== '') {
            throw new \Exception("Tenant 1 and Tenant 2 dispatches targeted the same phone unexpectedly");
        }

        // 2. Verify missing tenant credentials do NOT fall back to global .env even when .env is populated
        $db->execute(
            "UPDATE tenant_settings SET whatsapp_api_token = NULL, whatsapp_token_encrypted = 0, whatsapp_phone_number_id = NULL WHERE tenant_id = ?",
            [$tenant2Id]
        );
        $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = ? AND invoice_id = ?", [$tenant2Id, $inv2Id]);
        $enq2Missing = $svc->enqueueInvoices($tenant2Id, [$inv2Id]);
        $failRes = $svc->processSingleMessage((int)$enq2Missing['message_ids'][0], 'meta_cloud');
        if ($failRes['success'] !== false || !str_contains($failRes['error'] ?? '', 'credentials missing')) {
            throw new \Exception("Expected tenant with missing creds to fail instead of falling back to global .env: " . json_encode($failRes));
        }
    } finally {
        if ($prevEnvTok === null) unset($_ENV['WHATSAPP_CLOUD_API_TOKEN']); else $_ENV['WHATSAPP_CLOUD_API_TOKEN'] = $prevEnvTok;
        if ($prevEnvPid === null) unset($_ENV['WHATSAPP_PHONE_NUMBER_ID']); else $_ENV['WHATSAPP_PHONE_NUMBER_ID'] = $prevEnvPid;
        $db->execute("DELETE FROM whatsapp_messages WHERE invoice_id IN (?, ?)", [$inv1Id, $inv2Id]);
        $db->execute("DELETE FROM invoices WHERE id = ?", [$inv2Id]);
        $db->execute("DELETE FROM customers WHERE id = ?", [$cust2Id]);
        if ($createdRoute2) {
            $db->execute("DELETE FROM routes WHERE id = ?", [$route2Id]);
        }
        if (!$prevT2Settings) {
            $db->execute("DELETE FROM tenant_settings WHERE tenant_id = ?", [$tenant2Id]);
        } else {
            $db->execute(
                "UPDATE tenant_settings SET whatsapp_provider = ?, whatsapp_api_token = ?, whatsapp_token_encrypted = ?,
                 whatsapp_phone_number_id = ?, whatsapp_connection_status = ?, whatsapp_template_name = ? WHERE tenant_id = ?",
                [
                    $prevT2Settings['whatsapp_provider'] ?? 'browser',
                    $prevT2Settings['whatsapp_api_token'] ?? null,
                    (int)($prevT2Settings['whatsapp_token_encrypted'] ?? 0),
                    $prevT2Settings['whatsapp_phone_number_id'] ?? null,
                    $prevT2Settings['whatsapp_connection_status'] ?? 'disconnected',
                    $prevT2Settings['whatsapp_template_name'] ?? null,
                    $tenant2Id,
                ]
            );
        }
        if ($createdTempTenant) {
            $db->execute("DELETE FROM tenants WHERE id = ?", [$tenant2Id]);
        }
    }
}, $passed, $failed);

// Clean up test messages
$db->execute(
    "UPDATE tenant_settings SET whatsapp_provider = 'browser', whatsapp_api_token = NULL, whatsapp_token_encrypted = 0,
     whatsapp_phone_number_id = NULL, whatsapp_waba_id = NULL, whatsapp_meta_business_id = NULL,
     whatsapp_display_phone = NULL, whatsapp_verified_name = NULL, whatsapp_quality_rating = NULL,
     whatsapp_connection_type = 'manual', whatsapp_connection_status = 'disconnected', whatsapp_connected_at = NULL,
     whatsapp_template_name = NULL, whatsapp_template_status = NULL WHERE tenant_id = 1"
);
if (!empty($testInvoiceIds)) {
    $placeholders = implode(',', array_fill(0, count($testInvoiceIds), '?'));
    $db->execute("DELETE FROM whatsapp_messages WHERE tenant_id = 1 AND invoice_id IN ({$placeholders})", $testInvoiceIds);
}

echo "\n========================================================\n";
echo "   WHATSAPP TEST RESULTS: {$passed} PASSED, {$failed} FAILED\n";
echo "========================================================\n";

if ($failed > 0) {
    exit(1);
}
