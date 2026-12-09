# تشغيل تجربة مواقع العمال وتنبيهات الإدارة — فرع dev

## ما هو مفعّل في الكود؟
- على `APP_ENV=local|development|staging` تكون بوابة جمع الموقع، ومطابقة الزيارات، وتنبيهات الإدارة **مفعّلة كإعدادات افتراضية** في فرع `dev`، ما لم تُعطَّل بمتغيرات البيئة.
- على `APP_ENV=production|testing` تبقى **معطلة افتراضياً**.
- المنصة التجريبية المتاحة افتراضياً هي `android` فقط.
- لا يبدأ جمع أي موقع إلا بعد وجود **رابط HTTPS صالح**، وإدراج عامل محدد في التجربة، وعرض الإشعار له وقبوله، ومنح أذونات الجهاز.
- يمكن للعامل رفض التجربة والاستمرار بالتطبيق، أو إيقافها وإعادة تفعيلها لاحقاً. مشاركة الموقع أثناء المهمة المقبولة منفصلة عنها.

## قبل إطلاق التجربة على خادم dev
1. انشر فرع `dev` الخاص بالباك إند بما فيه صفحة `/legal/cleaning-worker-monitoring`، وتحقق أنها تعطي HTTP 200 من الهاتف والمتصفح عبر HTTPS. **بتاريخ 2026-11-23 أعاد هذا المسار 404 على `alnadha.net` و`dllni.mustafafares.com`، لذا لا يجوز اعتبار التجربة فعالة على أيٍّ منهما.**
2. تأكد أن `APP_ENV=staging` (أو `development`)، وأن `APP_URL=https://<actual-dev-host>` يشير إلى عنوان النطاق الذي نُشرت عليه الصفحة. لا تستخدم بيئة الإنتاج أو قاعدة بيانات الإنتاج.
3. إذا أردت تثبيت القيم صراحةً في إعدادات dev فقط:

```dotenv
CLEANING_WORKER_COMPLIANCE_ENABLED=true
CLEANING_WORKER_COMPLIANCE_ENABLED_PLATFORMS=android
CLEANING_WORKER_COMPLIANCE_NOTICE_VERSION=2026-11-23-v2
CLEANING_WORKER_COMPLIANCE_PRIVACY_URL=https://<actual-dev-host>/legal/cleaning-worker-monitoring
```

4. على خادم dev نفّذ `php artisan migrate --force` و`php artisan db:seed --class=Database\\Seeders\\Permissions\\WorkerCompliancePermissionsSeeder --force` و`php artisan optimize:clear`. تأكد من تشغيل `schedule:run` كل دقيقة ووجود عامل `queue:work` للمهام المؤجلة.
5. امنح مسؤول الاختبار صلاحية `cleaning.worker_compliance.configure`، وصلاحيات مشاهدة الحالات ومراجعتها لمن يحتاجها فقط. من صفحة العمال فعّل **إدراج في تجربة الموقع** لحساب عامل اختبار واحد بعد علمه وموافقته. لا تُدرج جميع العمال تلقائياً.
6. ابنِ تطبيق العامل من `dev` مع تحديد عنوان API الخاص بخادم **الاختبار فقط** عبر `flutter build apk --debug --dart-define=API_BASE_URL=https://<actual-dev-host>`؛ القيمة الافتراضية داخل التطبيق تشير إلى نطاق آخر، ولا يجوز اعتبارها تلقائياً خادم الاختبار. ثم حدث التطبيق على جهاز Android اختباري وسجّل الدخول. يجب ظهور إشعار واضح قبل صلاحيات الموقع، مع خيار الاستمرار دون مراقبة إضافية. عند القبول ابدأ السماح بالموقع الدقيق في المقدمة والخلفية وأذونات الإشعارات وفق حوار النظام.
7. تحقق من استقبال heartbeat والعينات في جداول التجربة، ومطابقة الزيارات بعد توفر موقع زيارة مؤهل، ومراجعة الحالات في Filament. تنبيهات الإدارة تُرسل داخل قاعدة بيانات Filament وتُعرض من لوحة التحكم، وليست إشعارات FCM للمدير.
8. اختبر إيقاف GPS، وإيقاف إذنه، وإغلاق التطبيق، وانقطاع الإنترنت، وانتهاء مدة الجلسة، ورفض المشاركة وتسجيل الخروج. لا تستنتج مخالفة تلقائياً من صمت GPS أو قرب الموقع.

## تشغيل المهام والتحقق
- `php artisan schedule:list` يعرض **purge/reconcile** المجدولين مسبقاً داخل `CleaningServiceProvider`، إضافةً إلى `cleaning:notify-stale-compliance-workers` المجدول كل 30 دقيقة. تجنّب جدولة الأمرين القديمين مرة ثانية.
- `php artisan cleaning:notify-stale-compliance-workers` يمكن استدعاؤه يدوياً للاختبار. يُرسل إشعاراً إجمالياً واحداً حتى مع تعدد العمال، ويحدّ تكرار الإشعارات مدة 55 دقيقة.
- `php artisan test tests/Feature/Cleaning/WorkerComplianceIngestionTest.php tests/Feature/Cleaning/WorkerCompliancePilotEnrollmentTest.php tests/Feature/Cleaning/WorkerComplianceHealthAlertTest.php tests/Feature/Cleaning/WorkerCompliancePrivacyNoticeTest.php`.

## قيود لا يجب تجاوزها
- لا يمكن ضمان الحصول على الموقع 24/7 بسبب قيود نظام التشغيل وإيقاف التطبيق والاتصال.
- **iOS:** لم يُنفَّذ مسار خلفي موثوق ولا توجد اختبارات على جهاز iPhone في هذه الجولة؛ لا تعرض التجربة على أجهزة iOS ولا تُجبر المستخدم على أذونات الموقع لاستخدام التطبيق.
- يخضع التتبع المستمر خارج المهام لمراجعة قانونية وموافقة سياسات Android وApple، ولا يُستخدم لتوقيع عقوبة آلية. 
- لا تستخدم سياسة الخصوصية التجريبية كاعتماد قانوني نهائي، بل أكمل بيانات الشركة ووسيلة اتصالها قبل الإطلاق العام.

## 2026-12-08: simplified rollout
The independent matching and notification flags were retired. Both are part of the authorized Android pilot workflow and stop when the retained collection safety interlock is disabled. This is not an approval for unconditional tracking or a production rollout. The HTTPS privacy notice, voluntary per-worker enrollment/consent and OS permissions remain required. No live settings or enrollment state were changed.

### Simplified admin observation workspace

- The proximity list and details show the worker and previously served customer's names instead of the historical booking reference, along with observed start/end and duration. Only existing authorized reviewers can see these names; raw addresses, coordinates and samples remain hidden, and notifications remain anonymous. The historical booking foreign key remains internal. If a booking has been deleted, its customer name is unavailable rather than inferred.
- The matcher requires a verified, unexpired historical service snapshot belonging to the same worker before creating a case and rechecks the exact snapshot inside the case transaction. A booking completed by another worker or an accepted but uncompleted assignment cannot authorize a case. Two different previously served customers at the same or overlapping site remain ambiguous and do not generate a named case.
- Duration is the observed interval between qualifying location reports, not proof of uninterrupted physical presence. Overlapping observations may extend a case; a disconnected run cannot inflate its duration. Existing site eligibility, cooldown, official-booking exclusions and consent gates remain unchanged.
- The worker list uses the existing overview-view permission to show an accessible GPS dot beside cleaning-worker names. Green: recent report with location services and required permission; red: recently reported services disabled; amber: required permission unavailable; gray: unknown, including a missing, stale (over five minutes), invalid or revoked session. The list refreshes every minute. A green dot is not proof of a valid current position.
- An Android app that loses location permission or services while refreshing an existing session attempts a health-only report before local tracking stops; local withdrawal remains possible without connectivity. The dot cannot establish the current device state if the app cannot contact the server.
