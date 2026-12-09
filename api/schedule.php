<?php
// GET: آخر جدول · POST: حفظ جدول جديد (يحل محل السابق) · DELETE: حذف الجدول
// خوارزمية Backtracking تعمل في الواجهة، والخادم يتحقق من سلامة البيانات قبل الحفظ
require __DIR__ . '/db.php';
$me = require_role(); // القراءة: الكل (الموظف يرى وردياته فقط) · الحفظ والحذف: المالك والمشرف
if (method() !== 'GET' && !in_array($me['role'], ['owner', 'supervisor'], true)) fail('تعديل الجدول للمالك والمشرف فقط', 403);

switch (method()) {
    case 'GET':
        $s = fetch_schedule();
        if ($s && $me['role'] === 'employee') {
            $s['items'] = array_values(array_filter($s['items'], fn($i) => $i['empId'] === $me['employeeId']));
        }
        respond($s);

    case 'POST':
        $in = body();
        $week = (string)($in['week'] ?? '');
        $d = DateTime::createFromFormat('!Y-m-d', $week);
        if (!$d || $d->format('Y-m-d') !== $week) fail('تاريخ بداية الأسبوع غير صحيح');
        $coverage = (int)num_in_range($in['coverage'] ?? 1, 1, 2, 'التغطية');
        $nodes = (int)num_in_range($in['nodes'] ?? 0, 0, 4294967295, 'عدد حالات البحث');
        $items = $in['items'] ?? null;
        if (!is_array($items) || count($items) !== 7 * 3 * $coverage) fail('عدد ورديات الجدول غير مكتمل');

        $empIds = array_column(fetch_employees(), 'id');
        $shiftCodes = db()->query('SELECT code FROM shifts')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($items as $it) {
            if (!is_array($it)) fail('بيانات الجدول غير صحيحة');
            if (!in_array((int)($it['empId'] ?? 0), $empIds, true)) fail('الجدول يحتوي موظفاً غير موجود');
            if (!in_array($it['shift'] ?? '', $shiftCodes, true)) fail('نوع وردية غير معروف');
            num_in_range($it['day'] ?? null, 0, 6, 'اليوم');
            num_in_range($it['coverage'] ?? null, 0, $coverage - 1, 'رقم المقعد');
        }
        // الخادم يعيد فحص قواعد السلامة، فلا يمكن حفظ جدول مخالف حتى لو تم تجاوز الواجهة
        $violations = schedule_violations(array_map(fn($it) => ['day' => (int)$it['day'], 'shift' => $it['shift'], 'empId' => (int)$it['empId']], $items));
        if ($violations) fail('الجدول لم يجتز فحص السلامة: ' . implode('، ', array_unique($violations)), 422);

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM schedules'); // نحتفظ بالجدول الحالي فقط
            $pdo->prepare('INSERT INTO schedules (week_start, coverage, search_nodes) VALUES (?, ?, ?)')
                ->execute([$week, $coverage, $nodes]);
            $sid = (int)$pdo->lastInsertId();
            $ins = $pdo->prepare(
                'INSERT INTO schedule_items (schedule_id, employee_id, day_index, shift_code, slot_index) VALUES (?, ?, ?, ?, ?)'
            );
            foreach ($items as $it) {
                $ins->execute([$sid, (int)$it['empId'], (int)$it['day'], $it['shift'], (int)$it['coverage']]);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            $pdo->rollBack();
            if ($e->getCode() === '23000') fail('الجدول فيه تكرار لنفس الوردية أو لنفس الموظف'); // مخالفة قيد UNIQUE
            throw $e;
        }
        respond(fetch_schedule(), 201);

    case 'DELETE':
        db()->exec('DELETE FROM schedules');
        respond(['deleted' => true]);

    default:
        fail('الطريقة غير مدعومة', 405);
}
