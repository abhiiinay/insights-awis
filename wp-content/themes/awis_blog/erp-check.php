<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/erp.php';
header('Content-Type: text/plain; charset=utf-8');

echo "ERP_MODE: ", defined('ERP_MODE') ? ERP_MODE : '(not set)', "\n";
if (!function_exists('erp_is_direct')) {
    exit("erp-direct.php NOT loaded: copy the new erp.php and erp-direct.php from erp-direct.zip into includes/\n");
}
echo "direct mode active: ", erp_is_direct() ? "yes" : "NO - set define('ERP_MODE', 'direct'); in includes/config.php", "\n";
$cfg = erp_direct_cfg();
echo "database: ", $cfg['db']['dsn'], "  user: ", $cfg['db']['user'], "\n\n";

try { $pdo = erp_direct_db(); echo "connect: OK\n"; }
catch (Throwable $e) { exit("connect FAILED: " . $e->getMessage() . "\n"); }

foreach (array_keys($cfg['student_tables']) as $t) {
    try { $pdo->query("SELECT std_reg_num, std_inst_id, std_name, std_dob, std_father_mob, std_status FROM `$t` LIMIT 1"); echo "$t: OK\n"; }
    catch (Throwable $e) { echo "$t: FAILED - ", $e->getMessage(), "\n"; }
}
try { $pdo->query("SELECT id, insti_name, insti_short_name FROM institutions LIMIT 1"); echo "institutions: OK\n"; }
catch (Throwable $e) { echo "institutions: FAILED - ", $e->getMessage(), "\n"; }

echo "\nTESTPORTAL01 lookup: ", json_encode(erp_get_student('TESTPORTAL01')), "\n";
echo "\ndata folder: ", portal_data_dir(), "\n";