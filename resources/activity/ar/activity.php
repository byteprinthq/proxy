<?php

return [
    'server' => [
        'proxy' => [
            'create' => 'أضاف النطاق :name للعنوان :address',
            'update' => 'غيّر :changed في النطاق :name',
            'pause' => 'أوقف النطاق :name مؤقتًا',
            'resume' => 'شغّل النطاق :name من جديد',
            'moved' => 'يقود النطاق :name الآن إلى :address بعد سحب منفذه',
            'lost' => 'انتقل النطاق :name إلى خادم آخر أثبت ملكيته',
            'allow' => 'سمح بالاسم :name للخادم :server',
            'disallow' => 'ألغى السماح بالاسم :name للخادم :server',
            'delete' => 'أزال النطاق :name',
        ],
    ],
    'admin' => [
        'proxy' => [
            'settings' => 'غيّر إعدادات نطاقات الويب: :changed',
            'delete' => 'أزال النطاق :name من الخادم :server',
        ],
    ],
];
