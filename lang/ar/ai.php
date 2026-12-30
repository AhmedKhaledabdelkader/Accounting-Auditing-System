<?php

// ما يُبلَّغ به المستخدم عند تعذّر خدمة الذكاء الاصطناعي (App\Support\Llm\ProviderException).
return [
    'retry' => 'تعذّر الاتصال بخدمة الذكاء الاصطناعي مؤقتًا. أعد المحاولة بعد قليل.',
    'rejected' => 'رفضت خدمة الذكاء الاصطناعي الطلب: :reason',
    'missing_key' => 'مفتاح خدمة :provider غير مضبوط. اضبط :env في ملف ‎.env ثم شغّل php artisan queue:restart.',
];
