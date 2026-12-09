<?php
// اتصال قاعدة البيانات ودوال مشتركة لكل ملفات الـ API
// معلومات الاتصال في config.php (متغيرات البيئة SS_DB_* تتقدم عليها إن وُجدت)
require __DIR__ . '/config.php';
define('DB_HOST', getenv('SS_DB_HOST') ?: $DB_CONFIG['host']);
define('DB_NAME', getenv('SS_DB_NAME') ?: $DB_CONFIG['name']);
define('DB_USER', getenv('SS_DB_USER') ?: $DB_CONFIG['user']);
define('DB_PASS', getenv('SS_DB_PASS') !== false ? getenv('SS_DB_PASS') : $DB_CONFIG['pass']);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

set_exception_handler(function (Throwable $e) {
    error_log('[safe-schedule] ' . $e->getMessage());
    respond(['error' => 'خطأ في الخادم أو في الاتصال بقاعدة البيانات'], 500);
});

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER, DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false, // Prepared statements حقيقية ضد SQL Injection
            ]
        );
    }
    return $pdo;
}

function respond($data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $code = 400): void {
    respond(['error' => $message], $code);
}

function body(): array {
    $data = json_decode(file_get_contents('php://input'), true);
    return is_array($data) ? $data : [];
}

// بعض الاستضافات تمنع PUT وDELETE، فالواجهة ترسل POST مع ?_method=PUT أو DELETE
function method(): string {
    $m = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $override = strtoupper($_GET['_method'] ?? '');
    if ($m === 'POST' && in_array($override, ['PUT', 'DELETE'], true)) return $override;
    return $m;
}

// رقم داخل نطاق محدد، وإلا رسالة خطأ
function num_in_range($value, float $lo, float $hi, string $label): float {
    if (!is_numeric($value) || $value < $lo || $value > $hi) {
        fail("قيمة غير صحيحة: $label (المسموح من $lo إلى $hi)");
    }
    return (float)$value;
}

// ---------- الجلسات والصلاحيات ----------

function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('ss_sid');
    session_set_cookie_params([
        'httponly' => true,       // الجافاسكربت ما يقدر يقرأ الكوكي
        'samesite' => 'Strict',   // يمنع إرسال الكوكي من مواقع ثانية (حماية CSRF)
        'secure'   => !empty($_SERVER['HTTPS']),
        'path'     => '/',
    ]);
    session_start();
}

// المستخدم الحالي من قاعدة البيانات في كل طلب (لو انحذف أو تغيّر دوره يطبَّق فوراً)
function current_user(): ?array {
    start_session();
    if (empty($_SESSION['uid'])) return null;
    $st = db()->prepare('SELECT id, username, display_name, role, employee_id FROM users WHERE id = ?');
    $st->execute([$_SESSION['uid']]);
    $u = $st->fetch();
    if (!$u) { $_SESSION = []; return null; }
    return [
        'id' => (int)$u['id'], 'username' => $u['username'], 'name' => $u['display_name'],
        'role' => $u['role'], 'employeeId' => $u['employee_id'] === null ? null : (int)$u['employee_id'],
    ];
}

// يرفض الطلب إذا المستخدم غير مسجل أو دوره غير مسموح
function require_role(string ...$roles): array {
    if (method() !== 'GET' && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) {
        fail('نوع الطلب غير مسموح', 415); // طبقة حماية إضافية ضد CSRF
    }
    $u = current_user();
    if (!$u) fail('سجّل الدخول أولاً', 401);
    if ($roles && !in_array($u['role'], $roles, true)) fail('ليس لديك صلاحية لهذا الإجراء', 403);
    return $u;
}

function users_count(): int {
    return (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
}

// ---------- التحقق من سلامة الجدول في الخادم (نفس قواعد الواجهة) ----------

function fatigue_peak(array $mine): float {
    $f = 0; $run = 0; $peak = 0;
    for ($d = 0; $d < 7; $d++) {
        $a = array_filter($mine, fn($x) => $x['day'] === $d);
        if (!$a) { $run = 0; $f = max(0, $f - 2.5); }
        else {
            $run++;
            $night = (bool)array_filter($a, fn($x) => $x['shift'] === 'N');
            $f += ($night ? 2 : 1) + ($run > 4 ? 0.5 * ($run - 4) : 0);
        }
        $peak = max($peak, $f);
    }
    return $peak;
}

// $items: [day, shift, empId] · يرجع قائمة المخالفات (فاضية = الجدول آمن)
function schedule_violations(array $items): array {
    $s = fetch_settings();
    $shifts = [];
    foreach (db()->query('SELECT code, start_hour, end_hour FROM shifts') as $r) $shifts[$r['code']] = $r;
    $names = []; $limits = [];
    foreach (fetch_employees() as $e) { $names[$e['id']] = $e['name']; $limits[$e['id']] = $e['limit']; }

    $byEmp = [];
    foreach ($items as $it) {
        $sh = $shifts[$it['shift']];
        $start = ($it['day'] * 24 + (int)$sh['start_hour']) * 60;
        $byEmp[$it['empId']][] = ['day' => $it['day'], 'shift' => $it['shift'], 'start' => $start,
                                  'end' => $start + ((int)$sh['end_hour'] - (int)$sh['start_hour']) * 60];
    }
    $errors = [];
    foreach ($byEmp as $id => $mine) {
        $n = $names[$id] ?? "#$id";
        usort($mine, fn($a, $b) => $a['start'] <=> $b['start']);
        for ($i = 1; $i < count($mine); $i++) {
            $rest = ($mine[$i]['start'] - $mine[$i - 1]['end']) / 60;
            if ($rest < 0) $errors[] = "$n: ورديتان متداخلتان";
            elseif ($rest < $s['minRest']) $errors[] = "$n: راحة $rest ساعة فقط";
        }
        $run = 0; $nights = 0;
        for ($d = 0; $d < 7; $d++) {
            $today = array_filter($mine, fn($x) => $x['day'] === $d);
            $run = $today ? $run + 1 : 0;
            if ($run === $s['maxDays'] + 1) $errors[] = "$n: أيام عمل متتالية أكثر من الحد";
            $nights = array_filter($today, fn($x) => $x['shift'] === 'N') ? $nights + 1 : 0;
            if ($nights === $s['maxNights'] + 1) $errors[] = "$n: ليالٍ متتالية أكثر من الحد";
        }
        $hours = array_sum(array_map(fn($x) => ($x['end'] - $x['start']) / 60, $mine));
        if ($hours > min($limits[$id] ?? $s['maxHours'], $s['maxHours'])) $errors[] = "$n: تجاوز الساعات الأسبوعية";
        if (fatigue_peak($mine) > $s['maxFatigue']) $errors[] = "$n: التعب التراكمي أعلى من الحد";
    }
    return $errors;
}

// ---------- دوال قراءة مشتركة (تُرجع البيانات بنفس الشكل الذي تتوقعه الواجهة) ----------

function fetch_employees(): array {
    $rows = db()->query('SELECT id, name, weekly_limit FROM employees ORDER BY id')->fetchAll();
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'limit' => (int)$r['weekly_limit']], $rows);
}

function fetch_settings(): array {
    $r = db()->query('SELECT * FROM settings WHERE id = 1')->fetch();
    if (!$r) {
        db()->exec('INSERT INTO settings (id) VALUES (1)');
        $r = db()->query('SELECT * FROM settings WHERE id = 1')->fetch();
    }
    return [
        'minRest'    => (int)$r['min_rest'],
        'maxNights'  => (int)$r['max_nights'],
        'maxDays'    => (int)$r['max_days'],
        'maxHours'   => (int)$r['max_hours'],
        'maxFatigue' => (float)$r['max_fatigue'],
    ];
}

// آخر جدول محفوظ (أو null). وقت البداية والنهاية يُحسب من جدول shifts بدل تخزينه مكرراً
function fetch_schedule(): ?array {
    $s = db()->query('SELECT * FROM schedules ORDER BY id DESC LIMIT 1')->fetch();
    if (!$s) return null;
    $st = db()->prepare(
        'SELECT i.employee_id, i.day_index, i.shift_code, i.slot_index, sh.start_hour, sh.end_hour
         FROM schedule_items i JOIN shifts sh ON sh.code = i.shift_code
         WHERE i.schedule_id = ? ORDER BY i.day_index, sh.start_hour, i.slot_index'
    );
    $st->execute([$s['id']]);
    $items = [];
    foreach ($st as $r) {
        $start = ((int)$r['day_index'] * 24 + (int)$r['start_hour']) * 60;
        $items[] = [
            'day'      => (int)$r['day_index'],
            'shift'    => $r['shift_code'],
            'start'    => $start,
            'end'      => $start + ((int)$r['end_hour'] - (int)$r['start_hour']) * 60,
            'coverage' => (int)$r['slot_index'],
            'empId'    => (int)$r['employee_id'],
        ];
    }
    return [
        'id'       => (int)$s['id'],
        'ok'       => true,
        'week'     => $s['week_start'],
        'coverage' => (int)$s['coverage'],
        'nodes'    => (int)$s['search_nodes'],
        'items'    => $items,
    ];
}
