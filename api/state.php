<?php
// GET: بيانات التطبيق عند فتحه حسب صلاحية المستخدم
// الموظف يستلم جدوله فقط، والمشرف والمالك يستلمون الجدول كاملاً
require __DIR__ . '/db.php';

if (method() !== 'GET') fail('الطريقة غير مدعومة', 405);
$u = current_user();
if (!$u) respond(['error' => 'سجّل الدخول أولاً', 'needSetup' => users_count() === 0], 401);

$employees = fetch_employees();
$schedule = fetch_schedule();

if ($u['role'] === 'employee') {
    $employees = array_values(array_filter($employees, fn($e) => $e['id'] === $u['employeeId']));
    if ($schedule) {
        $schedule['items'] = array_values(array_filter($schedule['items'], fn($i) => $i['empId'] === $u['employeeId']));
    }
}

respond([
    'user'      => $u,
    'employees' => $employees,
    'settings'  => fetch_settings(),
    'schedule'  => $schedule,
]);
