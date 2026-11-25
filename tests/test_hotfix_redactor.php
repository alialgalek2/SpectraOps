<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Hotfix/Redactor.php';

use FleetHub\Hotfix\Redactor;

$passed = 0;
$failed = 0;

function assertRed(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo " [PASS] {$label}\n";
    } else {
        $failed++;
        echo " [FAIL] {$label}\n";
    }
}

echo "========================================================\n";
echo "Running Hotfix Redactor Unit Tests\n";
echo "========================================================\n\n";

$tmpEnv = tempnam(sys_get_temp_dir(), 'env_red_');
file_put_contents($tmpEnv, "AI_API_KEY=sk-test-super-secret-9999\nDB_PASSWORD=MyDbPass!42\nAPP_ENV=production\n");

$redactor = new Redactor($tmpEnv);

$sample = <<<TXT
Uncaught PDOException in mysql://admin:SecretPass123@db.internal:3306/prod
DSN: mysql:host=127.0.0.1;dbname=app;password=DbSecret99
Authorization: Bearer flt_abc123def456789012345678
AI Key: sk-test-super-secret-9999
DB Pass: MyDbPass!42
License: SPEC-PRISM-9F2C-4A81
Google: AIzaSyDummyKey12345678901234567890
Contact: operator@school.edu
Config array: ['api_key' => 'my_secret_value_123', 'password' => "hunter22"]
-----BEGIN RSA PRIVATE KEY-----
MIIEowIBAAKCAQEA1234567890
-----END RSA PRIVATE KEY-----
TXT;

$out = $redactor->redact($sample);

assertRed(!str_contains($out, 'SecretPass123'), 'Redacts URI password');
assertRed(!str_contains($out, 'DbSecret99'), 'Redacts DSN password');
assertRed(!str_contains($out, 'flt_abc123def456789012345678'), 'Redacts Bearer / flt_ token');
assertRed(!str_contains($out, 'sk-test-super-secret-9999'), 'Redacts .env AI_API_KEY value');
assertRed(!str_contains($out, 'MyDbPass!42'), 'Redacts .env DB_PASSWORD value');
assertRed(!str_contains($out, 'SPEC-PRISM-9F2C-4A81'), 'Redacts SPEC license key');
assertRed(!str_contains($out, 'AIzaSyDummyKey12345678901234567890'), 'Redacts Google AIza API key');
assertRed(!str_contains($out, 'operator@school.edu'), 'Redacts email address');
assertRed(!str_contains($out, 'my_secret_value_123'), 'Redacts array api_key literal');
assertRed(!str_contains($out, 'hunter22'), 'Redacts array password literal');
assertRed(!str_contains($out, 'MIIEowIBAAKCAQEA1234567890'), 'Redacts PEM private key block');

// Test code window extraction (~60 lines)
$tmpCode = tempnam(sys_get_temp_dir(), 'code_win_');
$lines = [];
for ($i = 1; $i <= 100; $i++) {
    $lines[] = ($i === 50) ? '$pass = "TopSecretLine50";' : "// line {$i}";
}
file_put_contents($tmpCode, implode("\n", $lines));
$win = $redactor->extractCodeWindow($tmpCode, 50, 30);
assertRed(str_contains($win, '>>>   50 |'), 'Code window marks target line');
assertRed(!str_contains($win, 'TopSecretLine50'), 'Code window redacts secrets inside extracted lines');
assertRed(!str_contains($win, '// line 1' . "\n") && !str_contains($win, '// line 95'), 'Code window respects ~60 line bounds');

@unlink($tmpEnv);
@unlink($tmpCode);

echo "\n========================================================\n";
echo "Test Results: {$passed} Passed, {$failed} Failed\n";
echo "========================================================\n";
exit($failed > 0 ? 1 : 0);
