<?php
// إدارة الحسابات (للمالك فقط)
// GET: القائمة · POST: إنشاء حساب مشرف أو موظف · PUT: تغيير كلمة المرور · DELETE ?id=: حذف حساب
require __DIR__ . '/db.php';
$me = require_role('owner');

switch (method()) {
    case 'GET':
        $rows = db()->query(
            'SELECT u.id, u.username, u.display_name, u.role, u.employee_id, e.name AS employee_name
             FROM users u LEFT JOIN employees e ON e.id = u.employee_id ORDER BY FIELD(u.role, "owner", "supervisor", "employee"), u.id'
        )->fetchAll();
        respond(array_map(fn($r) => [
            'id' => (int)$r['id'], 'username' => $r['username'], 'name' => $r['display_name'], 'role' => $r['role'],
            'employeeId' => $r['employee_id'] === null ? null : (int)$r['employee_id'], 'employeeName' => $r['employee_name'],
        ], $rows));

    case 'POST':
        $in = body();
        $role = $in['role'] ?? '';
        if (!in_array($role, ['supervisor', 'employee'], true)) fail('الدور يجب أن يكون مشرف أو موظف');
        $username = trim((string)($in['username'] ?? ''));
        $password = (string)($in['password'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) fail('اسم المستخدم: 3 أحرف إنجليزية أو أرقام على الأقل');
        if (strlen($password) < 8) fail('كلمة المرور 8 أحرف على الأقل');

        $employeeId = null;
        if ($role === 'employee') {
            $employeeId = filter_var($in['employeeId'] ?? null, FILTER_VALIDATE_INT);
            $st = db()->prepare('SELECT name FROM employees WHERE id = ?');
            $st->execute([$employeeId]);
            $name = $st->fetchColumn();
            if (!$employeeId || $name === false) fail('اختر الموظف المرتبط بالحساب');
        } else {
            $name = trim((string)($in['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 100) fail('اكتب اسم المشرف');
        }
        try {
            db()->prepare('INSERT INTO users (username, display_name, password_hash, role, employee_id) VALUES (?, ?, ?, ?, ?)')
                ->execute([$username, $name, password_hash($password, PASSWORD_DEFAULT), $role, $employeeId]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') fail('اسم المستخدم مستخدم، أو الموظف لديه حساب مسبقاً');
            throw $e;
        }
        respond(['id' => (int)db()->lastInsertId()], 201);

    case 'PUT':
        $in = body();
        $id = filter_var($in['id'] ?? null, FILTER_VALIDATE_INT);
        $password = (string)($in['password'] ?? '');
        if (strlen($password) < 8) fail('كلمة المرور 8 أحرف على الأقل');
        $st = db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
        $st->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
        if ($st->rowCount() === 0) fail('الحساب غير موجود', 404);
        respond(['updated' => $id]);

    case 'DELETE':
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === $me['id']) fail('ما تقدر تحذف حسابك');
        $st = db()->prepare("DELETE FROM users WHERE id = ? AND role <> 'owner'");
        $st->execute([$id]);
        if ($st->rowCount() === 0) fail('الحساب غير موجود', 404);
        respond(['deleted' => $id]);

    default:
        fail('الطريقة غير مدعومة', 405);
}
