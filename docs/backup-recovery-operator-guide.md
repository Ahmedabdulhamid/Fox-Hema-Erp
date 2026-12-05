# Backup and recovery operator guide / دليل النسخ الاحتياطي والاستعادة

## English

### Customer workflow

1. Select **Create Backup** to queue a backup. Existing readiness checks and permissions still
   apply.
2. Select **Download Recovery Package** to save an authenticated recovery package for the latest
   successful backup. The encrypted backup download remains available as a secondary option.
3. Select **Verify Backup**, choose a backup, and request isolated verification. Archive integrity
   confirms the encrypted archive; successful isolated recovery additionally verifies restoration
   into an isolated database and files workspace. Verification does not change live business data.
   Neither result alone declares production recovery readiness.

### Independently preserve

Keep the recovery kit, independent backup-encryption key, application secrets (including `APP_KEY`
where required), matching application release and `composer.lock`, compatible database/server and
native client versions, and trusted package-signing public keys with their matching key IDs outside
the application and package. After signing-key rotation, select the historical public key by the
package's key ID from the independently maintained trust registry; never trust a package-supplied
key. Keep the separate recovery-result signing private key on the recovery host and its matching
public key and key ID independently for finalization.

### Replacement-server workflow

Prepare a fresh loopback database target, isolated private recovery root, and two empty media
directories. Configure `BACKUP_REPLACEMENT_PUBLIC_MEDIA_PARENT` and
`BACKUP_REPLACEMENT_PRIVATE_MEDIA_PARENT` to the trusted existing parent directories; each
destination must be an immediate child of its configured parent. Keep application traffic,
workers, scheduler, and web server stopped.

Launch the guided workflow from the application release that matches the package:

    php app/Modules/BackupRestore/Console/recovery-wizard.php

The wizard asks for the private package and kit, independently trusted package and result keys,
trusted destination parents, and empty media destinations. It checks the signed package and
prerequisites before database creation, then asks separately for `REPLACE` and `FINALIZE`
approvals. Cancellation before replacement approval creates no recovery database; cancellation
before finalization leaves the verified database and media quarantined.

After recovery, configure the exact matching application release, database connection, secrets,
media roots, and service ownership manually. Media permissions are checked for the recovery
process identity; no broad `chmod` or `chown` is performed. If the application runs as a different
identity, confirm its read access manually before enabling traffic.

Complete and document acceptance checks for authentication, critical business workflows, database
reads, media reads/uploads, and required integrations before enabling traffic, workers, or the
scheduler. The recovered database remains quarantined for deliberate configuration. The owner
marker proves recovery ownership only; it does not prove that database contents have remained
unchanged since verification.

## العربية

### خطوات العميل

1. اختر **إنشاء نسخة احتياطية** لبدء طلب النسخ؛ تظل الصلاحيات وفحوص الجاهزية الحالية مطبقة.
2. اختر **تحميل حزمة الاستعادة** لحفظ حزمة موثقة لأحدث نسخة ناجحة. يظل تنزيل النسخة المشفرة
   متاحًا كخيار إضافي.
3. اختر **التحقق من إمكانية الاستعادة**، ثم حدد نسخة واطلب التحقق المعزول. يؤكد تحقق الأرشيف
   سلامة النسخة المشفرة، بينما يتحقق نجاح الاستعادة المعزولة أيضًا من الاستعادة إلى قاعدة بيانات
   وملفات معزولة. لا يغيّر التحقق بيانات العمل المباشرة، ولا تعني أي نتيجة وحدها الجاهزية للإنتاج.

### مواد يجب حفظها بشكل مستقل

احفظ خارج التطبيق والحزمة: ملف الاستعادة الخاص، ومفتاح تشفير النسخ المستقل، وأسرار التطبيق
(بما فيها `APP_KEY` عند الحاجة)، وإصدار التطبيق المطابق و`composer.lock`، وإصدارات قاعدة البيانات
والعميل الأصلي المتوافقة، ومفاتيح التحقق العامة لتوقيع الحزم ومعرفاتها المطابقة. بعد تدوير مفتاح
التوقيع، اختر المفتاح العام التاريخي حسب معرف الحزمة من سجل الثقة المستقل؛ لا تثق بمفتاح تقدمه
الحزمة. احفظ مفتاح توقيع نتيجة الاستعادة الخاص منفصلًا على خادم الاستعادة، واحفظ مفتاحه العام
ومعرفه المطابقين بشكل مستقل لإتمام التثبيت.

### الاستعادة إلى خادم بديل

جهّز هدف قاعدة بيانات جديدًا على loopback، وجذر استعادة خاصًا معزولًا، ومجلدي وسائط فارغين.
اضبط `BACKUP_REPLACEMENT_PUBLIC_MEDIA_PARENT` و
`BACKUP_REPLACEMENT_PRIVATE_MEDIA_PARENT` على المجلدين الأبويين الموثوقين الموجودين؛ يجب أن يكون
كل مجلد وجهة ابنًا مباشرًا للمجلد الأبوي المحدد. أوقف حركة التطبيق والعمال والجدولة وخادم الويب.

شغّل المعالج التفاعلي من إصدار التطبيق المطابق للحزمة:

    php app/Modules/BackupRestore/Console/recovery-wizard.php

سيطلب المعالج مسارات الحزمة وملف الاستعادة الخاص والمفاتيح الموثوقة ومجلدات الوسائط الفارغة.
يتحقق من الحزمة والمتطلبات قبل إنشاء قاعدة البيانات، ثم يطلب موافقتين منفصلتين: `REPLACE` و
`FINALIZE`. الإلغاء قبل موافقة الاستعادة لا ينشئ قاعدة بيانات، والإلغاء قبل التثبيت يترك قاعدة
البيانات والوسائط المعزولة محفوظة.

بعد الاستعادة، اضبط يدويًا إصدار التطبيق المطابق واتصال قاعدة البيانات والأسرار ومسارات الوسائط
وملكية الخدمة. يتحقق النظام من إمكانية الوصول للوسائط بهوية عملية الاستعادة دون تنفيذ `chmod`
أو `chown` واسع. إذا كانت هوية التطبيق مختلفة، فتحقق يدويًا من صلاحية القراءة قبل تشغيله.

أكمل ووثق فحوص قبول تسجيل الدخول وسير العمل الأساسي وقراءة قاعدة البيانات والوسائط والرفع
والتكاملات المطلوبة قبل تشغيل الحركة أو العمال أو الجدولة. تبقى قاعدة البيانات المعاد استعادتها
معزولة حتى إعدادها عمدًا. يثبت سجل الملكية أن قاعدة البيانات تخص عملية الاستعادة فقط؛ ولا يثبت
أن محتوياتها لم تتغير منذ التحقق.
