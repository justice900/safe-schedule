<?php
// GET: إعدادات السلامة · PUT: حفظ الإعدادات (مع التحقق من النطاقات)
require __DIR__ . '/db.php';
$me = require_role(); // القراءة لأي مستخدم مسجل، والتعديل للمالك والمشرف (FR-07)

switch (method()) {
    case 'GET':
        respond(fetch_settings());

    case 'PUT':
    case 'POST':
        if (!in_array($me['role'], ['owner', 'supervisor'], true)) fail('تعديل إعدادات السلامة للمالك والمشرف فقط', 403);
        $in = body();
        $minRest    = (int)num_in_range($in['minRest']    ?? null, 8, 24, 'أقل راحة بين الورديات');
        $maxNights  = (int)num_in_range($in['maxNights']  ?? null, 1, 5,  'أقصى ليالٍ متتالية');
        $maxDays    = (int)num_in_range($in['maxDays']    ?? null, 2, 7,  'أقصى أيام عمل متتالية');
        $maxHours   = (int)num_in_range($in['maxHours']   ?? null, 8, 60, 'ساعات العمل الأسبوعية');
        $maxFatigue = round(num_in_range($in['maxFatigue'] ?? null, 3, 15, 'حد التعب التراكمي') * 2) / 2;

        db()->prepare(
            'INSERT INTO settings (id, min_rest, max_nights, max_days, max_hours, max_fatigue)
             VALUES (1, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE min_rest = VALUES(min_rest), max_nights = VALUES(max_nights),
               max_days = VALUES(max_days), max_hours = VALUES(max_hours), max_fatigue = VALUES(max_fatigue)'
        )->execute([$minRest, $maxNights, $maxDays, $maxHours, $maxFatigue]);
        respond(fetch_settings());

    default:
        fail('الطريقة غير مدعومة', 405);
}
