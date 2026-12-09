<?php
// تسجيل الدخول والخروج وإنشاء حساب المالك أول مرة
// GET: المستخدم الحالي · POST {action: login | logout | setup}
require __DIR__ . '/db.php';

if (method() === 'GET') {
    respond(['user' => current_user(), 'needSetup' => users_count() === 0]);
}
if (method() !== 'POST') fail('الطريقة غير مدعومة', 405);
if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) fail('نوع الطلب غير مسموح', 415);

$in = body();
start_session();

switch ($in['action'] ?? '') {
    case 'login':
        $st = db()->prepare('SELECT id, password_hash FROM users WHERE username = ?');
        $st->execute([trim((string)($in['username'] ?? ''))]);
        $u = $st->fetch();
        if (!$u || !password_verify((string)($in['password'] ?? ''), $u['password_hash'])) {
            usleep(400000); // إبطاء محاولات التخمين
            fail('اسم المستخدم أو كلمة المرور غير صحيحة', 401);
        }
        session_regenerate_id(true); // منع Session Fixation
        $_SESSION['uid'] = (int)$u['id'];
        respond(['user' => current_user()]);

    case 'logout':
        $_SESSION = [];
        session_destroy();
        respond(['user' => null]);

    case 'setup': // مسموح مرة وحدة فقط: لما ما فيه أي مستخدم
        if (users_count() > 0) fail('تم إنشاء حساب المالك مسبقاً', 403);
        [$username, $name, $password] = validate_new_user($in);
        db()->prepare('INSERT INTO users (username, display_name, password_hash, role) VALUES (?, ?, ?, ?)')
            ->execute([$username, $name, password_hash($password, PASSWORD_DEFAULT), 'owner']);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)db()->lastInsertId();
        respond(['user' => current_user()], 201);

    default:
        fail('إجراء غير معروف');
}

function validate_new_user(array $in): array {
    $username = trim((string)($in['username'] ?? ''));
    $name = trim((string)($in['name'] ?? ''));
    $password = (string)($in['password'] ?? '');
    if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) fail('اسم المستخدم: 3 أحرف إنجليزية أو أرقام على الأقل');
    if ($name === '' || mb_strlen($name) > 100) fail('اكتب الاسم');
    if (strlen($password) < 8) fail('كلمة المرور 8 أحرف على الأقل');
    return [$username, $name, $password];
}
