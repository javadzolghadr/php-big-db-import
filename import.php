<?php
/**********************************************************************
 *  SQL ROW IMPORTER  —  Advanced Edition (+ Table Selection)
 *  ------------------------------------------------------------------
 *  - استریم فایل SQL سنگین، resume امن (بدون تکرار/گم‌شدن)
 *  - اسکن جدول‌ها قبل از ایمپورت + انتخاب با تیک
 *  - INSERT گروهی اول یکجا؛ اگر خورد، تک‌ردیف و فقط ردیف خراب رد می‌شود
 *  - ترنزاکشن، لاگ کامل خطا، سرعت/ETA
 **********************************************************************/

error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
@set_time_limit(0);
@ignore_user_abort(true);

/***********************
 * CONFIG
 ***********************/
$dbHost    = 'localhost';
$dbName    = 'DATABASE_NAME';
$dbUser    = 'DATABASE_USER';
$dbPass    = 'DATABASE_PASSWORD';
$dbCharset = 'utf8mb4';

$sqlFile       = __DIR__ . '/big-file.sql';

$stateFile     = __DIR__ . '/import-state.json';
$errorLogFile  = __DIR__ . '/import-errors.sql';
$errorJsonFile = __DIR__ . '/import-errors.json';
$scanStateFile = __DIR__ . '/import-scan.json';
$tablesFile    = __DIR__ . '/import-tables.json';
$selectFile    = __DIR__ . '/import-select.json';
$lockFile      = __DIR__ . '/import.lock';   // قفل برای جلوگیری از اجرای همزمان

$chunkBytes        = 1024 * 1024;  // 1MB در هر بار خواندن
$maxSecondsPerStep = 8;            // هر مرحله‌ی AJAX حداکثر چند ثانیه

$importStructure       = false;    // اجرای CREATE/ALTER/... هم؟ (اگر جدول‌ها هستند: false)
$useTransactions       = true;     // سرعت بالا (با importStructure خودکار خاموش می‌شود)
$convertToInsertIgnore = false;    // برای ادامه روی دیتای نصفه: true (تکراری‌ها بی‌صدا رد)
$maxErrorsStored       = 300;

/***********************
 * ROUTER
 ***********************/
if (isset($_GET['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $action = $_GET['action'];

        if ($action === 'reset') {
            if (!acquireLock($lockFile)) jsonExit(false, 'یک مرحله در حال اجراست؛ اول «توقف» کن و چند ثانیه صبر کن.');
            @unlink($stateFile); @unlink($errorLogFile); @unlink($errorJsonFile);
            jsonExit(true, 'Reset done');
        }
        if ($action === 'reset_scan') {
            if (!acquireLock($lockFile)) jsonExit(false, 'یک مرحله در حال اجراست؛ کمی صبر کن.');
            @unlink($scanStateFile); @unlink($tablesFile);
            jsonExit(true, 'Scan reset');
        }

        if (!file_exists($sqlFile)) {
            jsonExit(false, 'SQL file not found: ' . $sqlFile);
        }
        $totalSize = filesize($sqlFile);

        if ($action === 'status')   sendStatus(getState($stateFile), $totalSize);
        if ($action === 'step')     runImportStep($totalSize);
        if ($action === 'scan')     runScanStep($totalSize);
        if ($action === 'tables')   sendTables($totalSize);

        if ($action === 'select') {
            $raw  = file_get_contents('php://input');
            $data = json_decode($raw, true);
            $tabs = (is_array($data) && isset($data['tables']) && is_array($data['tables'])) ? $data['tables'] : null;
            if ($tabs === null) jsonExit(false, 'no tables provided');
            $sel = array_values(array_unique(array_map(function ($t) {
                return strtolower(trim($t));
            }, $tabs)));
            saveJson($selectFile, ['tables' => $sel]);
            jsonExit(true, 'انتخاب ذخیره شد (' . count($sel) . ' جدول)');
        }

        if ($action === 'errors') {
            $errors = file_exists($errorJsonFile) ? json_decode(file_get_contents($errorJsonFile), true) : [];
            if (!is_array($errors)) $errors = [];
            echo json_encode([
                'ok' => true,
                'errors' => array_slice(array_reverse($errors), 0, 60),
                'errorCount' => count($errors),
                'errorFile' => basename($errorLogFile)
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        jsonExit(false, 'Invalid action');
    } catch (Throwable $e) {
        jsonExit(false, $e->getMessage());
    }
}

/***********************
 * LOCK  (جلوگیری از اجرای همزمان چند مرحله)
 ***********************/
function acquireLock($lockFile) {
    $fp = @fopen($lockFile, 'c');
    if (!$fp) return true; // اگر نشد قفل بسازیم، جلوی کار را نگیر
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
        fclose($fp);
        return false; // مرحله‌ی دیگری در حال اجراست
    }
    // هندل را تا پایان اجرای اسکریپت باز نگه می‌داریم؛ با خاتمه‌ی پراسس آزاد می‌شود
    $GLOBALS['__lock_fp'] = $fp;
    return true;
}

function busyExit() {
    echo json_encode(['ok' => true, 'busy' => true, 'message' => 'مرحله‌ی دیگری در حال اجراست...'], JSON_UNESCAPED_UNICODE);
    exit;
}

/***********************
 * DB
 ***********************/
function connectDb() {
    global $dbHost, $dbName, $dbUser, $dbPass, $dbCharset;
    $pdo = new PDO(
        "mysql:host=$dbHost;dbname=$dbName;charset=$dbCharset",
        $dbUser, $dbPass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES $dbCharset",
            PDO::ATTR_TIMEOUT            => 15,
        ]
    );
    $pdo->exec("SET FOREIGN_KEY_CHECKS=0");
    $pdo->exec("SET UNIQUE_CHECKS=0");
    $pdo->exec("SET SQL_MODE=''");
    return $pdo;
}

/***********************
 * SCAN STEP  (لیست جدول‌ها)
 ***********************/
function runScanStep($totalSize) {
    global $sqlFile, $scanStateFile, $chunkBytes, $maxSecondsPerStep, $lockFile;

    if (!acquireLock($lockFile)) busyExit();

    $stepStart = microtime(true);
    $state = getScanState($scanStateFile);

    if (!empty($state['done'])) { sendScanStatus($state, $totalSize); }

    $handle = fopen($sqlFile, 'rb');
    if (!$handle) throw new Exception('Cannot open SQL file');

    fseek($handle, (int)$state['offset']);
    $buffer = (string)$state['buffer'];
    $tables = is_array($state['tables']) ? $state['tables'] : [];

    $eof = false;
    while (true) {
        if ((microtime(true) - $stepStart) > $maxSecondsPerStep) break;
        if (feof($handle)) { $eof = true; break; }

        $data = fread($handle, $chunkBytes);
        if ($data === false) throw new Exception('Cannot read SQL file');

        $buffer .= $data;
        $readPos = ftell($handle);

        $parts = splitSqlStatements($buffer);
        $buffer = array_pop($parts);
        foreach ($parts as $st) tallyStatement($st, $tables);

        $state['offset'] = $readPos;
    }

    if ($eof) {
        if (trim($buffer) !== '') {
            foreach (splitSqlStatements($buffer) as $st) {
                if (trim($st) !== '') tallyStatement($st, $tables);
            }
        }
        $buffer = '';
        $state['offset'] = $totalSize;
        $state['done'] = true;
        $state['message'] = 'اسکن کامل شد';
        writeTablesFile($tables);
    } else {
        $state['message'] = 'در حال اسکن جدول‌ها...';
    }

    fclose($handle);
    $state['buffer'] = $buffer;
    $state['tables'] = $tables;
    saveJson($scanStateFile, $state);
    sendScanStatus($state, $totalSize);
}

function tallyStatement($sql, &$tables) {
    $t = ltrim($sql);
    if ($t === '') return;

    if (preg_match('/^INSERT\b/i', $t)) {
        $name = extractTableName($t);
        if ($name === null) return;
        if (!isset($tables[$name])) $tables[$name] = ['inserts' => 0, 'bytes' => 0, 'create' => false];
        $tables[$name]['inserts']++;
        $tables[$name]['bytes'] += strlen($sql);
    } elseif (preg_match('/^CREATE\s+TABLE\b/i', $t)) {
        $name = extractCreateTableName($t);
        if ($name === null) return;
        if (!isset($tables[$name])) $tables[$name] = ['inserts' => 0, 'bytes' => 0, 'create' => false];
        $tables[$name]['create'] = true;
    }
}

function writeTablesFile($tables) {
    global $tablesFile;
    $list = [];
    foreach ($tables as $name => $info) {
        $list[] = [
            'name'    => $name,
            'inserts' => (int)$info['inserts'],
            'bytes'   => (int)$info['bytes'],
            'create'  => (bool)$info['create'],
        ];
    }
    usort($list, function ($a, $b) { return $b['bytes'] <=> $a['bytes']; });
    saveJson($tablesFile, $list);
}

function extractTableName($sql) {
    if (preg_match('/^INSERT\s+(?:IGNORE\s+)?INTO\s+`?([^\s`(]+)`?/i', ltrim($sql), $m)) {
        return $m[1];
    }
    return null;
}
function extractCreateTableName($sql) {
    if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([^\s`(]+)`?/i', ltrim($sql), $m)) {
        return $m[1];
    }
    return null;
}

function sendTables($totalSize) {
    global $tablesFile, $scanStateFile, $selectFile;

    $ready = file_exists($tablesFile);
    $list  = $ready ? json_decode(file_get_contents($tablesFile), true) : [];
    if (!is_array($list)) $list = [];

    $selected = null;
    if (file_exists($selectFile)) {
        $d = json_decode(file_get_contents($selectFile), true);
        if (is_array($d) && isset($d['tables']) && is_array($d['tables'])) $selected = $d['tables'];
    }

    $scan = getScanState($scanStateFile);
    $scanPercent = $totalSize > 0 ? min(100, round(((int)$scan['offset'] / $totalSize) * 100, 2)) : 0;

    echo json_encode([
        'ok'           => true,
        'ready'        => $ready,
        'tables'       => $list,
        'selected'     => $selected,                 // null => پیش‌فرض همه
        'scan_started' => ((int)$scan['offset']) > 0 || !empty($scan['done']),
        'scan_done'    => (bool)$scan['done'],
        'scan_percent' => $scanPercent,
        'scan_message' => $scan['message'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function sendScanStatus($state, $totalSize) {
    global $tablesFile;
    $percent = $totalSize > 0 ? min(100, round(((int)$state['offset'] / $totalSize) * 100, 2)) : 0;
    $list = [];
    if (!empty($state['done']) && file_exists($tablesFile)) {
        $list = json_decode(file_get_contents($tablesFile), true);
        if (!is_array($list)) $list = [];
    }
    echo json_encode([
        'ok'      => true,
        'done'    => (bool)$state['done'],
        'percent' => $percent,
        'message' => $state['message'],
        'tables'  => $list,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/***********************
 * SELECTION
 ***********************/
function loadSelectedSet() {
    global $selectFile;
    if (!file_exists($selectFile)) return null; // null => همه را ایمپورت کن
    $d = json_decode(file_get_contents($selectFile), true);
    if (!is_array($d) || !isset($d['tables']) || !is_array($d['tables'])) return null;
    return array_fill_keys($d['tables'], true); // کلیدها lowercase ذخیره شده‌اند
}

/***********************
 * IMPORT STEP
 ***********************/
function runImportStep($totalSize) {
    global $sqlFile, $stateFile, $chunkBytes, $maxSecondsPerStep, $lockFile;
    global $useTransactions, $importStructure;

    if (!acquireLock($lockFile)) busyExit();

    $stepStart = microtime(true);
    $state = getState($stateFile);
    if (!empty($state['done'])) sendStatus($state, $totalSize);

    $GLOBALS['selectedSet'] = loadSelectedSet();

    $txnActive = false;
    $pdo = connectDb();
    $useTxn = $useTransactions && !$importStructure;
    if ($useTxn) { $pdo->beginTransaction(); $txnActive = true; }

    $handle = fopen($sqlFile, 'rb');
    if (!$handle) throw new Exception('Cannot open SQL file');

    fseek($handle, (int)$state['offset']);
    $buffer = (string)$state['buffer'];

    $reachedEof = false;
    while (true) {
        if ((microtime(true) - $stepStart) > $maxSecondsPerStep) break;
        if (feof($handle)) { $reachedEof = true; break; }

        $data = fread($handle, $chunkBytes);
        if ($data === false) throw new Exception('Cannot read SQL file');

        $buffer .= $data;
        $readPos = ftell($handle);

        $parts = splitSqlStatements($buffer);
        $buffer = array_pop($parts);

        $broke = false;
        $count = count($parts);
        for ($i = 0; $i < $count; $i++) {
            executeStatement($pdo, $parts[$i], $state);
            if ((microtime(true) - $stepStart) > $maxSecondsPerStep) {
                $remaining = array_slice($parts, $i + 1);
                $buffer = implode('', $remaining) . $buffer; // رفع باگ: اجرانشده‌ها برمی‌گردند
                $broke = true;
                break;
            }
        }
        $state['offset'] = $readPos;
        if ($broke) break;
    }

    if ($reachedEof) {
        if (trim($buffer) !== '') {
            foreach (splitSqlStatements($buffer) as $tp) {
                if (trim($tp) !== '') executeStatement($pdo, $tp, $state);
            }
        }
        $buffer = '';
        $state['offset'] = $totalSize;
        $state['done'] = true;
        $state['message'] = 'تمام شد. ردیف‌های خراب در import-errors.sql ذخیره شده‌اند.';
    } else {
        $state['message'] = 'در حال ایمپورت...';
    }

    if ($txnActive) { $pdo->commit(); $txnActive = false; }
    fclose($handle);

    $state['buffer']  = $buffer;
    $state['elapsed'] = (float)$state['elapsed'] + (microtime(true) - $stepStart);

    // شبکه‌ی ایمنی: هرگز offset را عقب نبر (اگر به هر دلیلی پراسس دیگری جلوتر رفته باشد)
    $live = getStateRaw($stateFile);
    if (empty($state['done']) && $live !== null && (int)$live['offset'] > (int)$state['offset']) {
        sendStatus(array_merge($state, $live), $totalSize); // نسخه‌ی جلوتر را گزارش کن، عقب نرو
    }

    saveJson($stateFile, $state);
    sendStatus($state, $totalSize);
}

/***********************
 * EXECUTE ONE STATEMENT
 ***********************/
function executeStatement($pdo, $sql, &$state) {
    global $importStructure, $convertToInsertIgnore;
    $selectedSet = isset($GLOBALS['selectedSet']) ? $GLOBALS['selectedSet'] : null;

    $trimmed = ltrim($sql);
    if ($trimmed === '' || $trimmed === ';') return;

    if (!preg_match('/^INSERT\b/i', $trimmed)) {
        if ($importStructure && isStructureStatement($trimmed)) {
            try { $pdo->exec($trimmed); $state['structure_success']++; }
            catch (Throwable $e) { $state['structure_failed']++; saveSqlError($e->getMessage(), $trimmed, $state, 'STRUCTURE'); }
        } else {
            $state['skipped_structure']++;
        }
        return;
    }

    // فیلتر جدول‌های انتخاب‌شده
    if ($selectedSet !== null) {
        $table = extractTableName($trimmed);
        if ($table !== null && !isset($selectedSet[strtolower($table)])) {
            $state['skipped_table']++;
            return;
        }
    }

    $state['batch_total']++;
    $toRun = $convertToInsertIgnore ? forceInsertIgnore($trimmed) : $trimmed;

    // مرحله ۱: کل دسته یکجا
    try {
        $affected = $pdo->exec($toRun);
        $state['batch_success']++;
        $state['rows_success'] += ($affected !== false ? (int)$affected : 1);
        return;
    } catch (Throwable $e) {
        $state['batch_failed']++;
    }

    // مرحله ۲: شکستن به تک‌ردیف
    $rows = splitMultiInsert($trimmed);
    if ($rows === false) {
        $state['rows_failed']++;
        saveSqlError(lastError($pdo), $trimmed, $state, 'ROW');
        return;
    }
    foreach ($rows as $oneInsert) {
        $run = $convertToInsertIgnore ? forceInsertIgnore($oneInsert) : $oneInsert;
        try {
            $aff = $pdo->exec($run);
            $state['rows_success'] += ($aff !== false ? (int)$aff : 1);
        } catch (Throwable $e2) {
            $state['rows_failed']++;
            saveSqlError($e2->getMessage(), $oneInsert, $state, 'ROW');
        }
    }
}

function lastError($pdo) { $i = $pdo->errorInfo(); return isset($i[2]) ? $i[2] : 'Unknown error'; }
function isStructureStatement($sql) {
    return (bool)preg_match('/^(CREATE|ALTER|DROP|TRUNCATE|RENAME|SET|USE|LOCK|UNLOCK|REPLACE)\b/i', ltrim($sql));
}
function forceInsertIgnore($sql) { return preg_replace('/^\s*INSERT\s+(IGNORE\s+)?/i', 'INSERT IGNORE ', $sql, 1); }

/***********************
 * SPLIT MULTI INSERT
 ***********************/
function splitMultiInsert($sql) {
    $valuesPos = findTopLevelKeyword($sql, 'VALUES'); $kwLen = 6;
    if ($valuesPos === false) { $valuesPos = findTopLevelKeyword($sql, 'VALUE'); $kwLen = 5; }
    if ($valuesPos === false) return false;

    $prefix = substr($sql, 0, $valuesPos + $kwLen);
    $valuesPart = trim(substr($sql, $valuesPos + $kwLen));
    $valuesPart = rtrim(rtrim($valuesPart), ';');

    $rows = splitValueRows($valuesPart);
    if (count($rows) <= 1) return false;

    $out = [];
    foreach ($rows as $row) {
        $row = trim($row);
        if ($row === '') continue;
        $out[] = $prefix . ' ' . $row . ';';
    }
    return $out;
}

function findTopLevelKeyword($sql, $keyword) {
    $len = strlen($sql); $kw = strtoupper($keyword); $kwl = strlen($kw);
    $depth = 0; $inS = $inD = $inB = $esc = false;
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if ($esc) { $esc = false; continue; }
        if ($c === '\\' && ($inS || $inD)) { $esc = true; continue; }
        if ($c === "'" && !$inD && !$inB) { $inS = !$inS; continue; }
        if ($c === '"' && !$inS && !$inB) { $inD = !$inD; continue; }
        if ($c === '`' && !$inS && !$inD) { $inB = !$inB; continue; }
        if ($inS || $inD || $inB) continue;
        if ($c === '(') { $depth++; continue; }
        if ($c === ')') { if ($depth > 0) $depth--; continue; }
        if ($depth === 0 && ($c === 'V' || $c === 'v')) {
            if (strtoupper(substr($sql, $i, $kwl)) === $kw) {
                $before = $i > 0 ? $sql[$i - 1] : ' ';
                $after  = ($i + $kwl < $len) ? $sql[$i + $kwl] : ' ';
                $wb = ctype_alnum($before) || $before === '_';
                $wa = ctype_alnum($after) || $after === '_';
                if (!$wb && !$wa) return $i;
            }
        }
    }
    return false;
}

function splitValueRows($values) {
    $rows = []; $cur = ''; $len = strlen($values);
    $depth = 0; $inS = $inD = $esc = false;
    for ($i = 0; $i < $len; $i++) {
        $ch = $values[$i];
        if ($esc) { $cur .= $ch; $esc = false; continue; }
        if ($ch === '\\' && ($inS || $inD)) { $cur .= $ch; $esc = true; continue; }
        if ($ch === "'" && !$inD) { $inS = !$inS; $cur .= $ch; continue; }
        if ($ch === '"' && !$inS) { $inD = !$inD; $cur .= $ch; continue; }
        if (!$inS && !$inD) {
            if ($ch === '(') $depth++;
            if ($ch === ')') $depth--;
            if ($ch === ',' && $depth === 0) { $rows[] = trim($cur); $cur = ''; continue; }
        }
        $cur .= $ch;
    }
    if (trim($cur) !== '') $rows[] = trim($cur);
    return $rows;
}

/***********************
 * ERROR LOG
 ***********************/
function saveSqlError($error, $sql, &$state, $kind = 'ROW') {
    global $errorLogFile, $errorJsonFile, $maxErrorsStored;
    $num = (int)$state['rows_failed'] + (int)$state['structure_failed'];

    $block  = "\n\n==============================\n";
    $block .= "ERROR #$num  [$kind]\n";
    $block .= "TIME: " . date('Y-m-d H:i:s') . "\n";
    $block .= "ERROR: " . $error . "\n\nSQL:\n" . $sql . "\n";
    $block .= "==============================\n";
    @file_put_contents($errorLogFile, $block, FILE_APPEND);

    $errors = file_exists($errorJsonFile) ? json_decode(file_get_contents($errorJsonFile), true) : [];
    if (!is_array($errors)) $errors = [];

    $short = preg_replace('/\s+/', ' ', trim($sql));
    $short = mb_substr($short, 0, 800);
    $errors[] = ['number' => $num, 'kind' => $kind, 'time' => date('H:i:s'), 'error' => $error, 'sql_preview' => $short];
    if (count($errors) > $maxErrorsStored) $errors = array_slice($errors, -$maxErrorsStored);

    @file_put_contents($errorJsonFile, json_encode($errors, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

/***********************
 * STATE
 ***********************/
function getState($stateFile) {
    $default = [
        'offset' => 0, 'buffer' => '',
        'batch_total' => 0, 'batch_success' => 0, 'batch_failed' => 0,
        'rows_success' => 0, 'rows_failed' => 0,
        'skipped_structure' => 0, 'skipped_table' => 0,
        'structure_success' => 0, 'structure_failed' => 0,
        'elapsed' => 0.0, 'done' => false, 'message' => 'آماده',
    ];
    if (file_exists($stateFile)) {
        $raw = file_get_contents($stateFile);
        $j = json_decode($raw, true);
        // اگر فایل خراب بود، به‌جای ریست‌شدن به صفر، خطا بده تا پیشرفت گم نشود
        if (!is_array($j)) throw new Exception('فایل وضعیت خراب است. اگر ادامه ممکن نبود، «ریست» بزن.');
        return array_merge($default, $j);
    }
    return $default;
}

function getStateRaw($f) {
    if (!file_exists($f)) return null;
    $j = json_decode(file_get_contents($f), true);
    return is_array($j) ? $j : null;
}

function getScanState($f) {
    $default = ['offset' => 0, 'buffer' => '', 'tables' => [], 'done' => false, 'message' => 'آماده'];
    if (file_exists($f)) {
        $j = json_decode(file_get_contents($f), true);
        if (!is_array($j)) throw new Exception('فایل اسکن خراب است. «اسکن دوباره» را بزن.');
        return array_merge($default, $j);
    }
    return $default;
}

function saveJson($file, $data) {
    $tmp = $file . '.' . getmypid() . '.' . mt_rand() . '.tmp';
    @file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE));
    @rename($tmp, $file);
}

function sendStatus($state, $totalSize) {
    global $errorLogFile;
    $offset = (int)$state['offset'];
    $percent = $totalSize > 0 ? round(($offset / $totalSize) * 100, 2) : 0;

    $elapsed = max(0.001, (float)$state['elapsed']);
    $bps = $offset / $elapsed;
    $rps = (int)$state['rows_success'] / $elapsed;
    $remaining = max(0, $totalSize - $offset);
    $eta = $bps > 0 ? (int)round($remaining / $bps) : 0;

    echo json_encode([
        'ok' => true, 'done' => (bool)$state['done'],
        'offset' => $offset, 'total' => (int)$totalSize, 'percent' => min(100, $percent),
        'batch_total' => (int)$state['batch_total'], 'batch_success' => (int)$state['batch_success'], 'batch_failed' => (int)$state['batch_failed'],
        'rows_success' => (int)$state['rows_success'], 'rows_failed' => (int)$state['rows_failed'],
        'skipped_structure' => (int)$state['skipped_structure'], 'skipped_table' => (int)$state['skipped_table'],
        'structure_success' => (int)$state['structure_success'],
        'rows_per_sec' => round($rps, 1), 'mb_per_sec' => round($bps / 1048576, 2),
        'eta_sec' => $eta, 'elapsed_sec' => round($elapsed, 1),
        'message' => $state['message'],
        'errorFileExists' => file_exists($errorLogFile), 'errorFile' => basename($errorLogFile),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function jsonExit($ok, $message) { echo json_encode(['ok' => $ok, 'message' => $message], JSON_UNESCAPED_UNICODE); exit; }

/***********************
 * SQL STATEMENT SPLITTER  (statementها همراه ';'؛ عضو آخر = ناقص)
 ***********************/
function splitSqlStatements($sql) {
    $statements = []; $cur = ''; $len = strlen($sql);
    $inS = $inD = $inB = $lc = $bc = $esc = false;
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i]; $nx = $i + 1 < $len ? $sql[$i + 1] : '';
        if ($lc) { $cur .= $ch; if ($ch === "\n") $lc = false; continue; }
        if ($bc) { $cur .= $ch; if ($ch === '*' && $nx === '/') { $cur .= $nx; $i++; $bc = false; } continue; }
        if (!$inS && !$inD && !$inB) {
            if ($ch === '-' && $nx === '-') { $cur .= $ch . $nx; $i++; $lc = true; continue; }
            if ($ch === '#') { $cur .= $ch; $lc = true; continue; }
            if ($ch === '/' && $nx === '*') { $cur .= $ch . $nx; $i++; $bc = true; continue; }
        }
        if ($esc) { $cur .= $ch; $esc = false; continue; }
        if ($ch === '\\' && ($inS || $inD)) { $cur .= $ch; $esc = true; continue; }
        if ($ch === "'" && !$inD && !$inB) { $inS = !$inS; $cur .= $ch; continue; }
        if ($ch === '"' && !$inS && !$inB) { $inD = !$inD; $cur .= $ch; continue; }
        if ($ch === '`' && !$inS && !$inD) { $inB = !$inB; $cur .= $ch; continue; }
        if ($ch === ';' && !$inS && !$inD && !$inB) { $cur .= $ch; $statements[] = $cur; $cur = ''; continue; }
        $cur .= $ch;
    }
    $statements[] = $cur;
    return $statements;
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<title>SQL Row Importer — Advanced</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
    :root{ --green:#22c55e; --green-2:#bef264; --blue:#38bdf8; --yellow:#facc15;
        --card:rgba(255,255,255,.08); --line:rgba(255,255,255,.14); }
    *{box-sizing:border-box}
    body{margin:0; font-family:Tahoma,Arial,sans-serif;
        background:radial-gradient(circle at top right, rgba(34,197,94,.30), transparent 34%),
            radial-gradient(circle at bottom left, rgba(56,189,248,.26), transparent 36%),
            linear-gradient(135deg,#07111f,#111827 52%,#0f172a);
        min-height:100vh; display:flex; align-items:center; justify-content:center; color:#fff; padding:18px;}
    .box{width:min(980px,100%); background:rgba(255,255,255,.07); border:1px solid var(--line);
        border-radius:28px; padding:30px; box-shadow:0 30px 100px rgba(0,0,0,.5); backdrop-filter:blur(18px);}
    h1{margin:0; font-size:28px}
    .subtitle{margin:12px 0 22px; color:rgba(255,255,255,.72); line-height:1.95; font-size:14px}
    .subtitle b{color:var(--green-2)}
    .progress-wrap{height:26px; background:rgba(255,255,255,.13); border-radius:999px; overflow:hidden; position:relative}
    .progress{height:100%; width:0%; background:linear-gradient(90deg,var(--green),var(--green-2)); transition:width .3s ease}
    .progress-wrap .pct{position:absolute; inset:0; display:flex; align-items:center; justify-content:center; font-size:13px; font-weight:bold; color:#0b1220}
    .stats{display:grid; grid-template-columns:repeat(4,1fr); gap:12px; margin:22px 0}
    .stat{background:var(--card); border:1px solid rgba(255,255,255,.1); border-radius:18px; padding:14px 15px}
    .stat span{display:block; color:rgba(255,255,255,.6); font-size:12px; margin-bottom:8px}
    .stat strong{font-size:20px; direction:ltr; display:block; text-align:right}
    .stat.ok strong{color:var(--green-2)} .stat.bad strong{color:#fca5a5} .stat.info strong{color:var(--blue)}
    .buttons{display:flex; gap:12px; flex-wrap:wrap; margin-top:6px; align-items:center}
    button,a.download{border:0; border-radius:14px; padding:14px 22px; cursor:pointer; font-size:15px; font-weight:bold;
        text-decoration:none; display:inline-flex; align-items:center; justify-content:center; transition:.2s ease;}
    button:hover,a.download:hover{transform:translateY(-2px)}
    button:disabled{opacity:.45; cursor:not-allowed; transform:none}
    #startBtn{background:var(--green); color:#052e16; flex:1; min-width:160px}
    #pauseBtn{background:var(--yellow); color:#422006}
    #resetBtn{background:rgba(255,255,255,.15); color:#fff}
    a.download{background:var(--blue); color:#082f49}
    .auto{display:flex; align-items:center; gap:8px; color:rgba(255,255,255,.75); font-size:14px; margin-inline-start:auto}
    .auto input{width:18px; height:18px; accent-color:var(--green)}
    .message{margin-top:18px; padding:14px 16px; border-radius:14px; background:rgba(0,0,0,.26); color:rgba(255,255,255,.88); direction:ltr; text-align:left; word-break:break-word}

    /* ---- Table selection panel ---- */
    .tpanel{margin-top:18px; background:var(--card); border:1px solid var(--line); border-radius:20px; padding:18px}
    .tp-head{display:flex; align-items:center; justify-content:space-between; gap:12px; flex-wrap:wrap}
    .tp-title{font-size:16px; font-weight:bold}
    .tp-title small{display:block; color:rgba(255,255,255,.6); font-weight:normal; margin-top:4px; font-size:12px}
    .tp-actions{display:flex; gap:8px; flex-wrap:wrap}
    .mini{border-radius:11px; padding:9px 14px; font-size:13px; background:rgba(255,255,255,.14); color:#fff}
    #scanBtn{background:var(--blue); color:#082f49}
    .scanbar{height:10px; background:rgba(255,255,255,.13); border-radius:999px; overflow:hidden; margin:14px 0 6px}
    .scanbar > div{height:100%; width:0%; background:linear-gradient(90deg,var(--blue),#7dd3fc); transition:width .3s}
    .scanmsg{font-size:12px; color:rgba(255,255,255,.6); direction:ltr; text-align:left}
    .tlist{margin-top:14px; max-height:340px; overflow:auto; display:grid; gap:8px}
    .trow{display:flex; align-items:center; gap:12px; background:rgba(255,255,255,.05); border:1px solid rgba(255,255,255,.08);
        border-radius:12px; padding:10px 12px}
    .trow input{width:18px; height:18px; accent-color:var(--green); flex:none}
    .trow .tname{font-weight:bold; direction:ltr; flex:1; word-break:break-all}
    .trow .badge{font-size:11px; padding:3px 9px; border-radius:999px; background:rgba(255,255,255,.1); color:rgba(255,255,255,.8); direction:ltr; flex:none}
    .trow.off{opacity:.5}
    .tp-summary{margin-top:12px; font-size:13px; color:var(--green-2)}

    @media (max-width:820px){ .stats{grid-template-columns:1fr 1fr} h1{font-size:23px} }
</style>
</head>
<body>
<div class="box">
    <h1>SQL Row Importer <span style="font-size:14px;color:var(--green-2)">Advanced</span></h1>
    <div class="subtitle">
        اول جدول‌ها را <b>اسکن</b> کن، با تیک انتخاب کن کدام‌ها ایمپورت شوند، بعد <b>شروع</b> بزن.
        INSERT گروهی اول یکجا اجرا می‌شود؛ اگر خورد، تک‌ردیف می‌شود و فقط ردیف خراب رد و لاگ می‌شود.
    </div>

    <div class="progress-wrap">
        <div class="progress" id="progress"></div>
        <div class="pct" id="pct">0%</div>
    </div>

    <div class="stats">
        <div class="stat ok"><span>ردیف موفق</span><strong id="rows_success">0</strong></div>
        <div class="stat bad"><span>ردیف خراب</span><strong id="rows_failed">0</strong></div>
        <div class="stat"><span>دسته‌ی موفق / خراب</span><strong id="batches">0 / 0</strong></div>
        <div class="stat"><span>رد شده (جدول)</span><strong id="skipped_table">0</strong></div>
        <div class="stat info"><span>سرعت</span><strong id="rate">0 rows/s</strong></div>
        <div class="stat info"><span>زمان باقی‌مانده</span><strong id="eta">—</strong></div>
        <div class="stat"><span>حجم ایمپورت‌شده</span><strong id="imported">0 MB</strong></div>
        <div class="stat"><span>حجم کل</span><strong id="total">0 MB</strong></div>
    </div>

    <div class="buttons">
        <button id="startBtn">شروع ایمپورت</button>
        <button id="pauseBtn">توقف</button>
        <button id="resetBtn">ریست</button>
        <a class="download" id="downloadErrors" href="import-errors.sql" target="_blank" style="display:none;">دانلود گزارش خطا</a>
        <label class="auto"><input type="checkbox" id="autoResume" checked> ادامه‌ی خودکار</label>
    </div>

    <!-- ===== Table selection panel ===== -->
    <div class="tpanel">
        <div class="tp-head">
            <div class="tp-title">انتخاب جدول‌ها <small id="tpHint">برای دیدن لیست، اول اسکن کن</small></div>
            <div class="tp-actions">
                <button class="mini" id="scanBtn">اسکن جدول‌ها</button>
                <button class="mini" id="rescanBtn" style="display:none">اسکن دوباره</button>
                <button class="mini" id="selAll" style="display:none">انتخاب همه</button>
                <button class="mini" id="selNone" style="display:none">هیچ‌کدام</button>
            </div>
        </div>
        <div class="scanbar" id="scanWrap" style="display:none"><div id="scanBar"></div></div>
        <div class="scanmsg" id="scanMsg" style="display:none"></div>
        <div class="tlist" id="tlist"></div>
        <div class="tp-summary" id="tpSummary" style="display:none"></div>
    </div>

    <div class="message" id="message">آماده</div>

    <div class="errors-box" id="errorsBox" style="margin-top:18px; display:none">
        <div style="font-size:17px; margin-bottom:12px; color:#fecaca">آخرین ردیف‌های رد شده</div>
        <div id="errorsList"></div>
    </div>
</div>

<style>
    .error-item{background:rgba(127,29,29,.4); border:1px solid rgba(248,113,113,.32); border-radius:14px; padding:13px;
        margin-bottom:10px; direction:ltr; text-align:left; color:#fee2e2; overflow-wrap:anywhere}
    .error-item small{display:block; color:#fecaca; margin-bottom:7px}
    .error-item .sql{margin-top:8px; font-size:12px; opacity:.85; font-family:monospace}
</style>

<script>
let running=false, scanning=false;
let tables=[];                 // [{name,inserts,bytes,create}]
const checked=new Set();       // اسم جدول‌های تیک‌خورده (lowercase)

const $=id=>document.getElementById(id);
const startBtn=$('startBtn'),pauseBtn=$('pauseBtn'),resetBtn=$('resetBtn'),
      downloadErrors=$('downloadErrors'),autoResume=$('autoResume'),
      progress=$('progress'),pct=$('pct'),
      rows_success=$('rows_success'),rows_failed=$('rows_failed'),batches=$('batches'),
      skipped_table=$('skipped_table'),rate=$('rate'),eta=$('eta'),imported=$('imported'),total=$('total'),
      message=$('message'),errorsBox=$('errorsBox'),errorsList=$('errorsList'),
      scanBtn=$('scanBtn'),rescanBtn=$('rescanBtn'),selAll=$('selAll'),selNone=$('selNone'),
      scanWrap=$('scanWrap'),scanBar=$('scanBar'),scanMsg=$('scanMsg'),
      tlist=$('tlist'),tpHint=$('tpHint'),tpSummary=$('tpSummary');

const mb=b=>(b/1048576).toFixed(2)+' MB';
const fmtSize=b=> b>=1048576 ? (b/1048576).toFixed(1)+' MB' : (b/1024).toFixed(0)+' KB';
function fmtEta(s){ if(!s||s<=0) return '—'; const h=Math.floor(s/3600),m=Math.floor((s%3600)/60),x=s%60;
    if(h)return h+'h '+m+'m'; if(m)return m+'m '+x+'s'; return x+'s'; }

function updateUI(d){
    progress.style.width=d.percent+'%'; pct.textContent=d.percent+'%';
    rows_success.textContent=(d.rows_success||0).toLocaleString();
    rows_failed.textContent=(d.rows_failed||0).toLocaleString();
    batches.textContent=(d.batch_success||0).toLocaleString()+' / '+(d.batch_failed||0).toLocaleString();
    skipped_table.textContent=(d.skipped_table||0).toLocaleString();
    rate.textContent=(d.rows_per_sec||0).toLocaleString()+' rows/s';
    eta.textContent=fmtEta(d.eta_sec||0);
    imported.textContent=mb(d.offset||0); total.textContent=mb(d.total||0);
    message.textContent=d.message||'...';
    if(d.errorFileExists||(d.rows_failed||0)>0) downloadErrors.style.display='inline-flex';
}

async function get(action){ const r=await fetch('?action='+action+'&t='+Date.now()); const t=await r.text();
    try{return JSON.parse(t);}catch(e){throw new Error(t.substring(0,500));} }
async function post(action,body){ const r=await fetch('?action='+action+'&t='+Date.now(),
    {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(body)});
    return r.json(); }

/* ---------- TABLE SCAN ---------- */
function renderTables(){
    tlist.innerHTML='';
    if(!tables.length){ tpHint.textContent='جدولی پیدا نشد'; tpSummary.style.display='none'; return; }
    tpHint.textContent=tables.length+' جدول پیدا شد. تیک هرکدام را برای ایمپورت نگه دار.';
    rescanBtn.style.display='inline-flex'; selAll.style.display='inline-flex'; selNone.style.display='inline-flex';
    tables.forEach(t=>{
        const key=t.name.toLowerCase();
        const row=document.createElement('label'); row.className='trow'+(checked.has(key)?'':' off');
        row.innerHTML='<input type="checkbox" '+(checked.has(key)?'checked':'')+'>'+
            '<span class="tname">'+escapeHtml(t.name)+'</span>'+
            '<span class="badge">'+(t.inserts||0).toLocaleString()+' insert</span>'+
            '<span class="badge">'+fmtSize(t.bytes||0)+'</span>';
        const cb=row.querySelector('input');
        cb.addEventListener('change',()=>{ if(cb.checked)checked.add(key); else checked.delete(key);
            row.classList.toggle('off',!cb.checked); updateSummary(); });
        tlist.appendChild(row);
    });
    updateSummary();
}
function updateSummary(){
    let n=0,rows=0;
    tables.forEach(t=>{ if(checked.has(t.name.toLowerCase())){ n++; rows+=t.inserts||0; } });
    tpSummary.style.display='block';
    tpSummary.textContent='انتخاب‌شده: '+n+' جدول  •  '+rows.toLocaleString()+' دستور INSERT';
}
function applySelection(list){ // list=null => همه
    checked.clear();
    if(list===null){ tables.forEach(t=>checked.add(t.name.toLowerCase())); }
    else { list.forEach(x=>checked.add(String(x).toLowerCase())); }
}

async function runScan(){
    if(scanning) return; scanning=true;
    scanBtn.disabled=true; rescanBtn.disabled=true;
    scanWrap.style.display='block'; scanMsg.style.display='block';
    try{
        while(true){
            const d=await get('scan');
            if(d.busy){ scanMsg.textContent='منتظر مرحله‌ی دیگر...'; await new Promise(r=>setTimeout(r,500)); continue; }
            if(!d.ok){ scanMsg.textContent='خطا: '+(d.message||''); break; }
            scanBar.style.width=d.percent+'%';
            scanMsg.textContent=(d.message||'')+' — '+d.percent+'%';
            if(d.done){ tables=d.tables||[]; applySelection(null); renderTables();
                scanWrap.style.display='none'; scanMsg.style.display='none'; break; }
            await new Promise(r=>setTimeout(r,80));
        }
    }catch(e){ scanMsg.textContent='خطا: '+e.message; }
    scanning=false; scanBtn.disabled=false; rescanBtn.disabled=false;
}

scanBtn.addEventListener('click',runScan);
rescanBtn.addEventListener('click',async()=>{ await get('reset_scan'); tables=[]; checked.clear();
    tlist.innerHTML=''; tpSummary.style.display='none'; scanBar.style.width='0%'; runScan(); });
selAll.addEventListener('click',()=>{ tables.forEach(t=>checked.add(t.name.toLowerCase())); renderTables(); });
selNone.addEventListener('click',()=>{ checked.clear(); renderTables(); });

/* ---------- IMPORT ---------- */
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
let pumpRunning=false;   // فقط یک حلقه‌ی ایمپورت در کل صفحه

function stop(label){ running=false; startBtn.disabled=false; resetBtn.disabled=false; pauseBtn.disabled=true; if(label)startBtn.textContent=label; }

async function startImport(){
    if(running||pumpRunning) return;   // جلوگیری از راه‌اندازی حلقه‌ی دوم
    // ذخیره‌ی انتخاب جدول‌ها (اگر اسکن انجام شده)
    if(tables.length){
        const sel=tables.filter(t=>checked.has(t.name.toLowerCase())).map(t=>t.name);
        if(sel.length===0){ if(!confirm('هیچ جدولی تیک نخورده. همه ایمپورت شوند؟')){ return; } }
        else { const r=await post('select',{tables:sel}); message.textContent=r.message||'انتخاب ذخیره شد'; }
    }
    running=true; startBtn.textContent='در حال ایمپورت...'; pump();
}

async function pump(){
    if(pumpRunning) return;            // تک‌نخی: هیچ‌وقت دو حلقه همزمان اجرا نمی‌شود
    pumpRunning=true;
    startBtn.disabled=true; resetBtn.disabled=true; pauseBtn.disabled=false;
    while(running){
        let d;
        try{ d=await get('step'); }
        catch(e){ message.textContent='درخواست ناموفق: '+e.message; await loadErrors(); stop('ادامه‌ی ایمپورت'); break; }
        if(d.busy){ message.textContent='منتظر مرحله‌ی قبلی...'; await sleep(500); continue; }
        if(!d.ok){ message.textContent='خطای بحرانی: '+d.message; await loadErrors(); stop('ادامه‌ی ایمپورت'); break; }
        updateUI(d);
        if((d.rows_failed||0)>0||(d.batch_failed||0)>0) await loadErrors();
        if(d.done){ stop('تمام شد ✓'); startBtn.disabled=true; await loadErrors(); break; }
        await sleep(100);
    }
    pumpRunning=false;
}

startBtn.addEventListener('click',startImport);
pauseBtn.addEventListener('click',()=>{ stop('ادامه‌ی ایمپورت'); message.textContent='متوقف شد'; });
resetBtn.addEventListener('click',async()=>{
    if(running||pumpRunning){ alert('اول «توقف» کن و چند ثانیه صبر کن، بعد ریست بزن.'); return; }
    if(!confirm('ریست پیشرفت ایمپورت و حذف گزارش خطا؟ (لیست جدول‌ها می‌ماند)')) return;
    const r=await get('reset');
    if(!r.ok){ message.textContent=r.message; return; }
    stop('شروع ایمپورت');
    downloadErrors.style.display='none'; errorsBox.style.display='none'; errorsList.innerHTML='';
    await loadStatus();
});

async function loadStatus(){ const d=await get('status'); if(d.ok)updateUI(d); return d; }
async function loadErrors(){
    const d=await get('errors');
    if(!d.ok||!d.errors||d.errors.length===0){ errorsBox.style.display='none'; return; }
    errorsBox.style.display='block'; errorsList.innerHTML='';
    d.errors.forEach(err=>{ const div=document.createElement('div'); div.className='error-item';
        div.innerHTML='<small>#'+err.number+'  ['+(err.kind||'ROW')+']  '+(err.time||'')+'</small>'+
            '<strong>'+escapeHtml(err.error)+'</strong><div class="sql">'+escapeHtml(err.sql_preview)+'</div>';
        errorsList.appendChild(div); });
}
function escapeHtml(s){ return String(s).replaceAll('&','&amp;').replaceAll('<','&lt;')
    .replaceAll('>','&gt;').replaceAll('"','&quot;').replaceAll("'",'&#039;'); }

pauseBtn.disabled=true;
(async()=>{
    const d=await loadStatus(); await loadErrors();
    // اگر لیست جدول‌ها از قبل کش شده، نشانش بده
    const tb=await get('tables');
    if(tb.ok && tb.ready){ tables=tb.tables||[]; applySelection(tb.selected); renderTables(); }
    else if(tb.ok && tb.scan_started && !tb.scan_done){ tpHint.textContent='اسکن نیمه‌کاره — برای ادامه «اسکن جدول‌ها» را بزن'; }
    // ادامه‌ی خودکار ایمپورت
    if(autoResume.checked && d && d.ok && !d.done && (d.offset||0)>0 && !running && !pumpRunning){
        running=true; startBtn.textContent='در حال ایمپورت...'; pump();
    }
})();
</script>
</body>
</html>
