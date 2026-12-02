<div dir="rtl">

# تثبيت بوابة الدفع CryptoDAX في WHMCS

[English](INSTALL.md) · [Deutsch](INSTALL.de.md) · **العربية**

يشرح هذا الدليل تثبيت وحدة الدفع بالعملات المشفرة CryptoDAX (الإصدار 1.3.1) وإعدادها في WHMCS. الصور مأخوذة من تثبيت حقيقي لـ WHMCS، والأجزاء المهمة محددة بإطار أحمر.

## المتطلبات

| البند | القيمة |
| --- | --- |
| WHMCS | الإصدار 8.x أو 9.x (تم الاختبار على 9.1.2) |
| PHP | الإصدار 7.4 أو أحدث، مع إضافة cURL |
| كود الوحدة | أحدث إصدار على [github.com/Crypto-DAX/cryptodax-whmcs](https://github.com/Crypto-DAX/cryptodax-whmcs) |
| حساب CryptoDAX | مجاني وبدون KYC: [pay.cryptodax.io/register](https://pay.cryptodax.io/register) |
| مفتاح API | أنشئه في لوحة تحكم CryptoDAX من **Profile ← API Key**. يبدأ بـ `CD` ويُعرض مرة واحدة فقط. |
| مهمة Cron في WHMCS | تعمل كل 5 دقائق (الخطوة 5) |

## الخطوة 1: رفع الملفات إلى الخادم

نزّل أحدث إصدار من [github.com/Crypto-DAX/cryptodax-whmcs](https://github.com/Crypto-DAX/cryptodax-whmcs): اضغط **Code ← Download ZIP** في صفحة المستودع، أو نفّذ `git clone https://github.com/Crypto-DAX/cryptodax-whmcs.git` على الخادم. ارفع المجلدين `modules` و`includes` فقط إلى المجلد الجذر لـ WHMCS، أي المجلد الذي يحتوي على `init.php` و`configuration.php`. المجلدان `docker` و`tests` مخصصان للتطوير ولا حاجة لهما على الخادم. تُدمج المجلدات المرفوعة مع المجلدات الموجودة ولا تستبدل أي ملف من ملفات WHMCS.

| الملف أو المجلد | الوجهة على الخادم | الوظيفة |
| --- | --- | --- |
| `cryptodax.php` | `modules/gateways/` | البوابة نفسها |
| `callback/cryptodax.php` | `modules/gateways/callback/` | استقبال الـ Webhook وعودة العميل |
| المجلد `cryptodax/` | `modules/gateways/cryptodax/` | المكتبة وصفحة API check والشعار و`whmcs.json` |
| `hooks/cryptodax.php` | `includes/hooks/` | إعادة فحص الفواتير غير المدفوعة في كل تشغيل لـ Cron |

يجب أن تبقى ملفات المكتبة داخل `modules/gateways/cryptodax/`. يعتبر WHMCS كل ملف PHP موجود مباشرة في `modules/gateways/` بوابة دفع.

![بنية المجلدات بعد الرفع](images/01-folder-tree.jpg)

*الملفات الخضراء هي التي ترفعها من مستودع GitHub.*

## الخطوة 2: تفعيل الوحدة

منذ WHMCS 8 تُفعَّل البوابات من **Apps & Integrations**. وما دامت لا توجد بوابة مفعّلة، تعرض صفحة **Payment Gateways** فقط الرسالة «No Payment Gateways Active».

![صفحة Payment Gateways قبل التفعيل](images/02-no-gateways.jpg)

1. اذهب إلى **System Settings ← Apps & Integrations**.
2. اكتب `CryptoDAX` في مربع البحث أعلى اليمين. تظهر بطاقة **CryptoDAX** مع وصف قصير والفئة PAYMENTS.
3. اضغط على البطاقة ثم اضغط **Activate** في النافذة التي تُفتح.
4. بعد التفعيل يتحول الزر إلى **Manage**، وهو ينقلك إلى إعدادات البوابة.

![البحث عن Apps في System Settings](images/03-settings-apps.jpg)

*في System Settings ابحث عن «Apps» وافتح بطاقة Apps & Integrations.*

![قائمة المفتاح وApps & Integrations](images/04-wrench-menu.png)

*طريق مختصر: أيقونة المفتاح أعلى اليمين ← Apps & Integrations.*

![بطاقة CryptoDAX قبل التفعيل](images/05-app-card.jpg)

*بطاقة CryptoDAX قبل التفعيل. بعد التفعيل تظهر عليها علامة Active خضراء.*

![نافذة التفاصيل وزر Activate](images/06-activate.jpg)

*نافذة التفاصيل: الوصف والميزات والإصدار 1.3.1 وزر Activate.*

## الخطوة 3: مفتاح API وإعدادات البوابة

اذهب إلى **System Settings ← Payment Gateways** وافتح قسم **CryptoDAX (Crypto)**. ارجع إلى هنا كلما أردت تغيير الإعدادات. مفتاح API هو الحقل الإلزامي الوحيد، وبقية الحقول لها قيم افتراضية صحيحة.

| الحقل | ما تدخله |
| --- | --- |
| Show on Order Form | مُفعَّل حتى يرى العملاء البوابة |
| Display Name | الاسم الذي يراه العميل، مثل `Pay with crypto` |
| API key | مفتاحك الذي يبدأ بـ `CD` |
| Webhook secret | اختياري. يمكنك إنشاؤه في الخطوة 6. |
| Invoice lifetime | الافتراضي 30 دقيقة، والحد الأدنى 5 |
| API URL وCheckout URL | لا تغيّرهما إلا لبيئة sandbox |
| Debug log | فعّله فقط عند استكشاف الأخطاء |

اضغط **Save Changes**. يُفحص المفتاح لدى CryptoDAX فورًا. إذا رفضه CryptoDAX فلن يحفظ WHMCS الإعدادات وسيعرض السبب.

![إعدادات البوابة بعد Activate](images/07-gateway-settings.jpg)

*بعد Activate تظهر رسالة Success ونموذج الإعدادات. أدخل مفتاح API واضغط Save Changes.*

إذا كانت لديك أكثر من عملة في WHMCS، يظهر في هذا النموذج أيضًا الحقل **Convert To For Processing**. اضبطه على **USD** لأن فواتير CryptoDAX بالدولار الأمريكي. إذا كانت USD عملتك الوحيدة فلن يظهر هذا الحقل.

## الخطوة 4: System URL وStorefront Website

يرسل CryptoDAX الـ Webhooks فقط إلى النطاق المحفوظ كـ Storefront Website في لوحة التحكم، ويجب أن يطابق هذا النطاق System URL في WHMCS.

1. في WHMCS اذهب إلى **System Settings ← General Settings**، تبويب **General**، وتحقق من **WHMCS System URL**. يجب أن يكون العنوان الكامل لـ WHMCS مع https، مثل `https://your-whmcs.com/`.
2. في لوحة تحكم CryptoDAX اذهب إلى **Profile ← Business Information** وأدخل عنوان موقع WHMCS في **Storefront Website**، مثل `https://your-whmcs.com`. يجب أن يطابق النطاق System URL تمامًا، بما في ذلك وجود `www` أو عدمه.
3. في صفحة General Settings نفسها، اكتب اسم شركتك الحقيقي في **Company Name**. يظهر هذا الاسم في صفحة الدفع لدى CryptoDAX (مثل «Invoice #42 at Company Name»).

![حقل WHMCS System URL](images/08-system-url.jpg)

*حقل WHMCS System URL في General Settings.*

## الخطوة 5: إعداد Cron

إذا لم تعمل مهمة Cron أبدًا، تعرض **System Settings ← Automation Settings** الحالة Error و«Last Cron Invocation: Never». بدون Cron تبقى الفاتورة المدفوعة Unpaid إذا لم يصل الـ Webhook الخاص بها، ولا تعمل مهام WHMCS نفسها أيضًا (إنشاء الفواتير، تعليق الخدمات).

![حالة Cron في Automation Settings](images/09-cron-status.jpg)

*لم تعمل مهمة Cron أبدًا: Error وLast Cron Invocation: Never.*

في cPanel افتح **Cron Jobs** (أو نفّذ `crontab -e` على الخادم) وأضف السطر التالي:

<div dir="ltr">

```bash
*/5 * * * * php -q /path/to/whmcs/crons/cron.php
```

</div>

استبدل `/path/to/whmcs` بالمسار الفعلي لتثبيت WHMCS، مثل `/home/USER/public_html`. يمكنك معرفة المسار الدقيق من مزوّد الاستضافة أو من File Manager في cPanel. بعد 5 إلى 10 دقائق يجب أن يعرض Last Cron Invocation وقت التشغيل.

## الخطوة 6: API check وفاتورة اختبار

تفحص صفحة API check جميع الخطوات السابقة دفعة واحدة. افتحها من زر **Open API check** في إعدادات البوابة، أو مباشرة عبر `https://your-whmcs.com/modules/gateways/cryptodax/check.php`. لا تُفتح الصفحة إلا لمسؤول مسجّل الدخول.

![صفحة API check](images/10-api-check.jpg)

*زر Run API check.*

1. اضغط **Run API check**. هذا الفحص للقراءة فقط ولا ينشئ أي فاتورة.
2. يجب أن تظهر علامة ✔ خضراء في كل الصفوف. الصفوف التي عليها ℹ مجرد تذكير.
3. للتأكد النهائي اضغط **Create test invoice (1 USD)**. تُنشأ فاتورة حقيقية بقيمة 1 دولار تنتهي صلاحيتها بعد 5 دقائق، ولا تنتقل أي أموال ما لم يدفعها أحد.
4. الـ Webhook secret اختياري. لاستخدامه اضغط Generate في قسم **Webhook secret generator** واحفظ القيمة في لوحة تحكم CryptoDAX وفي حقل Webhook secret في البوابة.

مع مفتاح صالح وإعدادات صحيحة تبدو النتيجة مثل الصورة التالية: 7 فحوص ناجحة ولا أخطاء. يبقى تحذير Background check إلى أن تعمل مهمة Cron (الخطوة 5). إذا ظهر ✖ في أي صف، فالجدول التالي يوضح الخطوة التي يجب الرجوع إليها.

![نتيجة API check مع مفتاح صالح](images/11-api-check-result.jpg)

*مفتاح API والنطاق مخفيان في هذه الصورة.*

| الصف الفاشل | ما يجب فعله |
| --- | --- |
| API key أو Key permissions | أدخل مفتاحًا صالحًا واحفظه (الخطوة 3) |
| Client area | يُحلّ بحفظ مفتاح صالح |
| Currency | اضبط Convert To For Processing على USD (الخطوة 3) |
| Webhook URL | استثنِ مسار الـ callback في Cloudflare والجدار الناري (استكشاف الأخطاء) |
| Background check | أعِدّ مهمة Cron (الخطوة 5) |

## الخطوة 7: عملية شراء تجريبية

للاختبار، أنشئ من **System Settings ← Products/Services** مجموعة منتجات **Test** تكون فيها بوابة CryptoDAX فقط مفعّلة، ومنتجًا **CryptoDAX Test** بسعر لمرة واحدة قدره 1 دولار. تسير عملية الشراء التجريبية من جهة العميل كما يلي:

1. يسجّل العميل الدخول، ويفتح المتجر (`index.php?rp=/store/test`)، ويضغط **Order Now**.

![منتج CryptoDAX Test في المتجر](images/12-store.jpg)

2. في سلة التسوق يضغط العميل **Checkout**.

![سلة التسوق وزر Checkout](images/13-cart.jpg)

3. في صفحة Checkout تكون **CryptoDAX (Crypto)** محددة كطريقة دفع. يضغط العميل **Complete Order**.

![صفحة Checkout مع اختيار CryptoDAX](images/14-checkout.jpg)

*بيانات حساب العميل وعنوان IP مخفية في هذه الصورة.*

4. ينشئ WHMCS الفاتورة ويحوّل العميل تلقائيًا إلى البوابة. إذا لم يحدث التحويل يظهر زر **Pay Now**.

![التحويل التلقائي مع زر Pay Now](images/15-redirect.jpg)

5. تُفتح صفحة الدفع لدى CryptoDAX: المبلغ 1.00 USD، وعدّاد تنازلي لمدة 30 دقيقة، وقائمة العملات والشبكات. يختار العميل العملة ويدفع.

![صفحة الدفع لدى CryptoDAX](images/16-cryptodax-checkout.jpg)

6. بعد الدفع يعرض CryptoDAX الرسالة **Payment complete** ويعيد العميل إلى المتجر بعد بضع ثوانٍ. في هذا الاختبار دُفع 0.001666 BNB على شبكة BSC بمرجع الطلب WH5A1 (الفاتورة 5، المحاولة الأولى).

![رسالة Payment complete لدى CryptoDAX](images/17-payment-complete.jpg)

7. تتحول الفاتورة في WHMCS تلقائيًا إلى **PAID**. يُسجَّل tx hash كـ Reference في قسم Ledger ويصبح الرصيد صفرًا.

![فاتورة مدفوعة مع tx hash في Ledger](images/18-invoice-paid.jpg)

*بيانات العميل وعنوانه مخفية.*

8. في لوحة المسؤول تعرض صفحة **Billing ← Gateway Log** عملية الدفع مع رقم الفاتورة ومعرّف فاتورة CryptoDAX ومرجع الطلب والحالة paid وtx hash والنتيجة **Success**.

![سجل Success في Gateway Log](images/19-gateway-log.jpg)

نتيجة الاختبار: نجح المسار الكامل من تقديم الطلب حتى تحويل الفاتورة إلى Paid على WHMCS 9.1.2 دون أي تدخل يدوي.

## استكشاف الأخطاء

| المشكلة | الحل |
| --- | --- |
| الوحدة لا تظهر في Apps & Integrations | تأكد أن `cryptodax.php` موجود مباشرة داخل `modules/gateways/` وليس في مجلد فرعي. |
| عند الحفظ تظهر «CryptoDAX rejected this API key» | انسخ المفتاح كاملًا مرة أخرى. يجب أن يملك المفتاح صلاحية invoices وأن يطابق API URL (live أو sandbox). |
| يرى العملاء «temporarily unavailable» بدل الزر | المفتاح فارغ أو مرفوض. احفظ مفتاحًا صالحًا. |
| يرى العملاء «only available for USD» | اضبط Convert To For Processing على USD. |
| تم الدفع لكن الفاتورة بقيت Unpaid | تحقق من Storefront Website (الخطوة 4) ومن أن Cron يعمل (الخطوة 5). يُسجَّل السبب في **Billing ← Gateway Log**. |
| يظهر في Gateway Log «Amount below invoice» أو «Reference mismatch» | لم تُسجَّل الدفعة عمدًا. راجعها في لوحة تحكم CryptoDAX واتخذ القرار يدويًا. |
| تُرفض الـ Webhooks مع «bad signature» | يجب أن يكون Webhook secret متطابقًا في WHMCS ولوحة تحكم CryptoDAX. |
| Webhook URL يظهر ✖ في API check | غالبًا يعترض Cloudflare أو جدار ناري أو ذاكرة تخزين مؤقت المسار `modules/gateways/callback/`. استثنِ هذا المسار من قواعدها. |

لمزيد من التفاصيل، فعّل Debug log في إعدادات البوابة وافتح **Utilities ← Logs ← Module Log**. تُخفى مفاتيح API في السجل.

</div>
