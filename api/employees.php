<?php
// GET: قائمة الموظفين · POST: إضافة موظف · DELETE ?id=: حذف موظف
// أي تغيير في الموظفين يلغي الجدول الحالي لأنه لم يعد صالحاً
// القراءة: المالك والمشرف · الإضافة والحذف: المالك فقط (حذف الموظف يحذف حسابه تلقائياً)
require __DIR__ . '/db.php';
$me = require_role('owner', 'supervisor');

switch (method()) {
    case 'GET':
        respond(fetch_employees());

    case 'POST':
        if ($me['role'] !== 'owner') fail('إضافة الموظفين للمالك فقط', 403);
        $in = body();
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '') fail('اكتب اسم الموظف');
        if (mb_strlen($name) > 100) fail('الاسم طويل جداً (الحد 100 حرف)');
        $limit = (int)num_in_range($in['limit'] ?? 40, 8, 60, 'الحد الأسبوعي للساعات');

        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('INSERT INTO employees (name, weekly_limit) VALUES (?, ?)')->execute([$name, $limit]);
        $id = (int)$pdo->lastInsertId();
        $pdo->exec('DELETE FROM schedules');
        $pdo->commit();
        respond(['id' => $id, 'name' => $name, 'limit' => $limit], 201);

    case 'DELETE':
        if ($me['role'] !== 'owner') fail('حذف الموظفين للمالك فقط', 403);
        $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT);
        if (!$id) fail('رقم الموظف غير صحيح');

        $pdo = db();
        $pdo->beginTransaction();
        $st = $pdo->prepare('DELETE FROM employees WHERE id = ?');
        $st->execute([$id]);
        if ($st->rowCount() === 0) { $pdo->rollBack(); fail('الموظف غير موجود', 404); }
        $pdo->exec('DELETE FROM schedules');
        $pdo->commit();
        respond(['deleted' => $id]);

    default:
        fail('الطريقة غير مدعومة', 405);
}
