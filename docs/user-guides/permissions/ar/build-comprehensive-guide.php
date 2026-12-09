<?php

declare(strict_types=1);

use App\Modules\AccessManagement\Database\Seeders\AccessManagementSeeder;
use App\Modules\AccessManagement\Services\RoleTemplateCatalog;
use App\Modules\BackupRestore\Services\BackupPermissions;
use App\Modules\Inventory\Services\InventoryPermissions;
use App\Modules\Payments\Services\PaymentsPermissions;
use App\Modules\POS\Services\PosPermissions;
use App\Modules\Products\Services\ProductPermissions;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use App\Modules\Reporting\Services\InventoryReportingAccess;
use App\Modules\Reporting\Services\PosReportingAccess;
use App\Modules\Reporting\Services\ProfitabilityAccess;
use App\Modules\Reporting\Services\PurchasingReportingAccess;
use App\Modules\Reporting\Services\ReportingAccess;
use App\Modules\Reporting\Services\StockTransferReportingAccess;
use App\Modules\Reporting\Services\TreasuryReportingAccess;
use App\Modules\Sales\Services\SalesPermissions;
use App\Modules\StockTransfer\Services\StockTransferPermissions;
use App\Modules\Taxes\Services\DefinitionPermissions;
use App\Modules\Treasury\Services\TreasuryPermissions;

$root = dirname(__DIR__, 4);
require $root.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';

$ar = require $root.DIRECTORY_SEPARATOR.'lang'.DIRECTORY_SEPARATOR.'ar'.DIRECTORY_SEPARATOR.'permissions.php';
$en = require $root.DIRECTORY_SEPARATOR.'lang'.DIRECTORY_SEPARATOR.'en'.DIRECTORY_SEPARATOR.'permissions.php';
$roleAr = require $root.DIRECTORY_SEPARATOR.'lang'.DIRECTORY_SEPARATOR.'ar'.DIRECTORY_SEPARATOR.'role_templates.php';
$roleEn = require $root.DIRECTORY_SEPARATOR.'lang'.DIRECTORY_SEPARATOR.'en'.DIRECTORY_SEPARATOR.'role_templates.php';

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$translation = static function (array $source, string $key) use ($escape): string {
    $value = $source;
    foreach (explode('.', $key) as $segment) {
        if (! is_array($value) || ! array_key_exists($segment, $value)) {
            return $escape($key);
        }
        $value = $value[$segment];
    }

    return $escape(is_string($value) ? $value : $key);
};

$permissionLabel = static function (array $source, string $permission) use ($translation): string {
    return $translation($source, 'permissions.'.$permission);
};

$modules = [
    'access_management' => 'إدارة الوصول',
    'products' => 'المنتجات والبيانات الرئيسية',
    'inventory' => 'المخزون',
    'inventory_costing' => 'تكلفة المخزون',
    'purchasing' => 'المشتريات',
    'taxes' => 'الضرائب',
    'discounts' => 'الخصومات',
    'sales' => 'المبيعات',
    'pos' => 'نقطة البيع',
    'stock_transfers' => 'تحويلات المخزون',
    'payments' => 'المدفوعات',
    'treasury' => 'الخزينة',
    'reporting' => 'التقارير',
    'backup_restore' => 'النسخ الاحتياطي والاستعادة',
];

$inventory = [];
$add = static function (string $module, array $permissions) use (&$inventory): void {
    foreach ($permissions as $permission) {
        $inventory[$permission] = $module;
    }
};
$add('access_management', AccessManagementSeeder::PERMISSIONS);
$add('products', ProductPermissions::all());
$add('inventory', InventoryPermissions::all());
$add('purchasing', PurchasingPermissions::all());
$add('payments', PaymentsPermissions::all());
$add('treasury', TreasuryPermissions::all());
$add('taxes', DefinitionPermissions::all());
$add('pos', PosPermissions::all());
$add('sales', SalesPermissions::all());
$add('stock_transfers', StockTransferPermissions::all());
$add('backup_restore', BackupPermissions::all());
$add('reporting', [
    ReportingAccess::VIEW,
    ProfitabilityAccess::VIEW,
    InventoryReportingAccess::VIEW,
    TreasuryReportingAccess::VIEW,
    PosReportingAccess::VIEW,
    PurchasingReportingAccess::VIEW,
    StockTransferReportingAccess::VIEW,
]);

$inventoryPermissions = array_keys($inventory);
sort($inventoryPermissions);

$classify = static function (string $permission): array {
    if (str_starts_with($permission, 'backups.')) {
        return ['أمان النسخ الاحتياطي', 'sensitive'];
    }
    if (str_starts_with($permission, 'users.') || str_starts_with($permission, 'roles.') || str_starts_with($permission, 'permissions.') || str_starts_with($permission, 'locations.') || str_starts_with($permission, 'modules.') || str_starts_with($permission, 'sessions.') || str_starts_with($permission, 'auth_events.') || str_starts_with($permission, 'settings.')) {
        return ['إدارية / أمان', 'admin'];
    }
    if (str_contains($permission, '.confirm') || str_contains($permission, '.approve') || str_contains($permission, '.post') || str_contains($permission, '.reverse') || str_contains($permission, '.cancel') || str_contains($permission, '.delete') || str_contains($permission, '.update_reference_cost') || str_contains($permission, '.update_prices')) {
        return ['اعتماد / حساسة مالياً', 'financial'];
    }
    if (str_ends_with($permission, '.view') || str_contains($permission, '.view.')) {
        return ['عرض / للقراءة', 'read'];
    }

    return ['تشغيلية / مشروطة', 'operational'];
};

$templateDefinitions = RoleTemplateCatalog::definitions();
$roleNames = [
    'cashier' => 'أمين صندوق',
    'warehouse_keeper' => 'مسؤول مستودع',
    'branch_manager' => 'مدير فرع',
    'inventory_manager' => 'مدير مخزون',
    'purchasing_officer' => 'مسؤول مشتريات',
    'sales_officer' => 'مسؤول مبيعات',
    'accountant' => 'محاسب',
    'reports_viewer' => 'مطلع على التقارير',
];

$permissionTable = static function (array $permissions) use ($escape, $ar, $en, $inventory, $modules, $classify, $permissionLabel): string {
    if ($permissions === []) {
        return '<p class="note">لا توجد صلاحيات افتراضية لهذه المجموعة.</p>';
    }
    $items = [];
    foreach ($permissions as $permission) {
        [$classification, $kind] = $classify($permission);
        $items[] = '<li><span class="box">□</span> <strong>'.$permissionLabel($ar, $permission).'</strong>'
            .' — <span dir="ltr">'.$permissionLabel($en, $permission).'</span>'
            .' — <code>'.$escape($permission).'</code>'
            .' — '.$escape($classification)
            .' — '.$escape($modules[$inventory[$permission]] ?? $inventory[$permission]).'</li>';
    }

    return '<ul class="permission-list">'.implode('', $items).'</ul>';
};

$css = <<<'CSS'
@page { size: A4; margin: 15mm 14mm 16mm; }
body { direction: rtl; text-align: right; font-family: dejavusans; color: #172033; font-size: 10.5pt; line-height: 1.65; }
h1 { color: #174b83; font-size: 22pt; margin: 0 0 4mm; }
h2 { color: #174b83; font-size: 14pt; border-bottom: 1px solid #d5dfeb; padding-bottom: 2mm; margin: 7mm 0 3mm; }
h3 { color: #263b58; font-size: 11pt; margin: 4mm 0 2mm; }
p { margin: 2mm 0 3mm; }
.eyebrow { color: #596b82; font-size: 9pt; margin-bottom: 2mm; }
.lead { color: #40516a; font-size: 11pt; }
.card { border: 1px solid #d9e2ec; background: #f7f9fc; border-radius: 3mm; padding: 4mm; margin: 3mm 0; }
.note { border-right: 3px solid #d39322; background: #fff8e9; padding: 3mm 4mm; }
.danger { border-right-color: #b83a3a; background: #fff3f3; }
.permission-list { margin: 0; padding-right: 6mm; }
.permission-list li { margin: 1.5mm 0; }
.box { font-size: 12pt; }
.ltr { direction: ltr; unicode-bidi: embed; text-align: left; }
code { display: inline-block; font-size: 8pt; color: #28415f; background: #eef2f7; padding: 0.5mm 1.5mm; direction: ltr; unicode-bidi: embed; }
ol, ul { padding-right: 7mm; }
li { margin: 1mm 0; }
.footer { border-top: 1px solid #d9e2ec; color: #68778c; font-size: 8pt; margin-top: 8mm; padding-top: 2mm; }
CSS;

$html = '<html lang="ar" dir="rtl"><head><meta charset="utf-8"><style>'.$css.'</style></head><body>';
$html .= '<div class="cover"><h1>دليل إدارة المستخدمين والأدوار والصلاحيات</h1><div class="subtitle">نظام Fox &amp; Hema ERP</div><div class="meta">دليل عربي عملي لمساعدة مالك المنشأة على إعداد الموظفين والأدوار والمواقع<br>الإصدار: 2 ديسمبر 2026</div></div>';
$html .= '<h1>المقدمة</h1><p class="lead">هذا دليل مبني على التنفيذ الفعلي للمشروع، وليس افتراضات ERP عامة. يشرح كيفية إنشاء الموظفين والأدوار وتحديد عضويات المواقع دون منح صلاحيات أكثر من اللازم.</p>';
$html .= '<div class="card"><strong>المصدر القانوني للمحاسبة داخل النظام:</strong> حساب المستخدم + دور أو صلاحية مباشرة ضمن سياق الموقع + تفعيل الوحدة + اشتراطات الخدمة والموارد. الصلاحية وحدها ليست كافية عند غياب الموقع أو الجلسة أو الجهاز أو الدرج أو طريقة الدفع أو الصلاحيات الداخلية المطلوبة.</div>';

$html .= '<h2>جدول المحتويات</h2><p class="lead">تدرج هذه النسخة أقسام الأدوار والقواعد ومصفوفة الصلاحيات والمخزون الكامل والملحق الفني.</p>';

$html .= '<h2>الهيكل التنظيمي المقترح</h2><ul>'
    .'<li><strong>مالك/مدير عام:</strong> عدد 1؛ جميع المواقع؛ دور Super Admin حساس إداري.</li>'
    .'<li><strong>مدير نظام ومشرف نسخ احتياطي منفصل عند الإمكان:</strong> 1–2؛ النظام بالكامل؛ حساس تقني.</li>'
    .'<li><strong>مدير فرع:</strong> مدير لكل فرع؛ فرع واحد؛ إدارة تشغيلية.</li>'
    .'<li><strong>أمين صندوق / مشرف وردية:</strong> عدة أمناء حسب المناوبات والأجهزة؛ فرع واحد؛ تشغيلي أساسي.</li>'
    .'<li><strong>مسؤول مستودع / مدير مخزون:</strong> فريق المستودع حسب الأحجام؛ المستودع المركزي؛ مخزني تشغيلي.</li>'
    .'<li><strong>مسؤول مشتريات / مسؤول مبيعات:</strong> حسب حجم العمل؛ مواقع محددة؛ تشغيلي اختصاصي.</li>'
    .'<li><strong>محاسب / مطلع تقارير:</strong> حسب الحاجة؛ فروع ومواقع مراجعة؛ مالي وقراءة.</li>'
    .'<li><strong>مسؤول وصول المستخدمين:</strong> شخص موثوق واحد؛ المواقع المصرح بها؛ إداري حساس.</li>'
    .'</ul>';

$html .= '<h2>مبادئ العزل والفصل</h2><ul>'
    .'<li>لا تمنح الصلاحيات العامة عبر جميع المواقع إلا للأدوار الإدارية أو المحاسبية المحددة صراحةً.</li>'
    .'<li>لا يدمج أمين الصندوق صلاحيات ترحيل المخزون أو الاسترداد أو مراجعة التقارير المالية والتخزين إلا كاستثناء موثق.</li>'
    .'<li>اعتماد طلبات المخزون والتحويلات والمرتجعات لا ينبغي أن يحكمه الشخص الذي أنشأها.</li>'
    .'<li>ترحيل الفواتير والمدفوعات والعكس وإدارة الخزائن صلاحيات مستقلة وحساسة.</li>'
    .'<li>إنشاء نسخة احتياطية أقل حساسية من تنزيلها أو حذفها أو اعتماد استعادتها وتنفيذها.</li>'
    .'</ul>';

$html .= '<h2>دراسة قالب الكاشير وبيع نقطة البيع</h2><div class="note"><strong>النتيجة:</strong> لا تظهر فحوصات كود Eloquent Sales أو Inventory أو Payments داخل POS بمتطلبات actor.permission المباشرة لأنها تمر عبر <code>PosContext</code>؛ بل تتحقق من تفعيل الوحدات وربط المفاتيح بالسياق وصحة الجلسة والجهاز والموقع والدرج والمخطط المالي الداخلي.</div>';
$html .= '<p><strong>فحص الخروج عند التأكيد:</strong> يبدأ كود الصفحة بفحص وجود جلسة و<code>pos.checkout</code> ضمن الفرع النشط. ثم يستدعي خدمة الدفع لإنشاء/اعتماد أمر المبيعات وتسليم الطلب وترحيل التسليم وإنشاء وترحيل الفاتورة وتحصيل المدفوعات وتخصيصها، مع فحص <code>pos.view</code> و<code>pos.checkout</code> وصلاحيات Sales وPayments وInventory وInventory Costing وفق سياق POS.</p>';
$html .= '<h3>الإعتمادات الدقيقة في حساب كاشير طبيعي</h3>'.$permissionTable([
    'pos.view', 'pos.checkout', 'pos.shifts.open', 'pos.shifts.close',
]);
$html .= '<p class="note">الصلاحيات الإضافية في قالب الكاشير الاختياري:</p>'.$permissionTable([
    'payments.view', 'payments.allocations.create', 'payments.customers.manage',
    'pos.shifts.approve', 'pos.devices.manage', 'pos.cash_movements', 'pos.returns',
]);
$html .= '<h3>لماذا يمكن ظهور 403 في Livewire Update</h3><ol>'
    .'<li>حساب غير نشط أو عدم وجود عضوية نشطة في فرع نشط؛ سجل الصفحة يغلق الوصول عند عدم وجود location context.</li>'
    .'<li>غياب <code>pos.view</code> أو <code>pos.checkout</code>، أو عدم ربطها بوحدة POS المفعلة.</li>'
    .'<li>عدم وجود جلسة مفتوحة صادرة للمستخدم الحالي أو الجلسة مغلقة/قيد الإغلاق أو عدم تطابق معرف الدائرة والجهاز والفرع.</li>'
    .'<li>تعطل وحدة sales أو payments أو inventory أو inventory_costing أو عدم تطابق mapping في هذه الوحدات؛ وهذا مهم حتى إن كانت الصفحة تبدو متاحة.</li>'
    .'<li>اختيار عميل يتطلب <code>payments.allocations.create</code> حسب حساب العميل؛ وتحقق الاختيار منفصل لا يتم بمجرد امتلاك كاشير POS صلاحياته.</li>'
    .'<li>طريقة الدفع غير مهيأة للجهاز، أو درج النقد غير مرتبط بالموقع، أو الحساب غير نشط أو نوعه غير مطابق.</li>'
    .'<li>هذا لا يعني دائمًا أن الكاشير يفتقد إلى كل صلاحيات Sales أو Payments؛ فبعض فحوصات سياق POS تستخدم exemption مصممًا للسياق، بينما باقي الفحوصات قد تكون عيبًا تصميميًا إن اعتبرت العملية تحتاج صلاحية مباشرة غامضة.</li>'
    .'</ol>';

$html .= '<h2>أقسام الأدوار التفصيلية</h2>';
foreach ($templateDefinitions as $slug => $template) {
    $html .= '<section class="role"><h1>'.$roleNames[$slug].' <span class="ltr">'.($roleAr['names'][$slug] === $roleNames[$slug] ? '' : $roleAr['names'][$slug]).'</span></h1>';
    $html .= '<p class="lead">'.htmlspecialchars($roleAr['descriptions'][$slug], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').' / '.$escape($roleEn['descriptions'][$slug]).'</p>';
    $html .= '<div class="card"><strong>العدد المقترح:</strong> '.match ($slug) {
        'cashier' => 'عدة موظفين حسب المناوبات والأجهزة.',
        'warehouse_keeper' => 'فريق يعادل طاقم المستودع.',
        'branch_manager' => 'مدير واحد لكل فرع.',
        'inventory_manager' => 'مدير مخزون واحد أو اثنان للمواقع المخزنية.',
        'purchasing_officer' => 'موظف مشتريات واحد أو أكثر حسب الحجم.',
        'sales_officer' => 'موظفون حسب أحجام الفروع.',
        'accountant' => 'محاسب أو محاسبان حسب فصل الترحيل.',
        'reports_viewer' => 'مديرو الإشراف أو الموظفون المصرح لهم بالقراءة.',
        default => 'حسب الحاجة.',
    }.'</div>';
    $html .= '<h2>الصلاحيات المطلوبة</h2>'.$permissionTable($template['permissions']);
    $html .= '<h2>الصلاحيات المشروطة/اختيارية</h2>'.$permissionTable($template['optional']);
    $html .= '<h2>نطاق الموقع المسموح</h2><p>'.implode('، ', array_map(
        static fn (string $type): string => $type === 'branch' ? 'فرع نشط واحد أو أكثر حسب التفويض' : 'المستودع المركزي أو المواقع المخزنية النشطة',
        $template['location_types'],
    )).'</p>';
    $html .= '<h2>خطوات الإعداد والتحقق</h2><ol>'
        .'<li>أنشئ الحساب وتأكد أنه نشط ويمكنه تغيير كلمة المرور عند أول دخول إن كان ذلك مطلوبًا.</li>'
        .'<li>عيّن عضوية الموقع النشط الصحيح؛ لا يعتمد النظام على الصلاحية وحدها لتجاوز أعضاء المواقع.</li>'
        .'<li>أنشئ دورًا جديدًا بالموقع، ثم استخدم قالب القاعدة وراجع الصلاحيات المختارة.</li>'
        .'<li>لا تحدد صلاحيات الاعتماد والترحيل والعكس والنسخ الاحتياطي تلقائيًا؛ أضفها فقط للمهام الفعلية.</li>'
        .'<li>اختبر بإصدار read-only أو أكشن آمن لا ينشئ معاملات مالية أو مخزنية حقيقية.</li>'
        .'</ol>';
    $html .= '<h2>اعتماديات منفصلة</h2><p>';
    $html .= match ($slug) {
        'cashier' => 'POS هو البوابة الأساسية؛ افتح الورديه وحدد الجهاز والدرج وطريقة الدفع. اختياريًا يلزم <code>payments.allocations.create</code> لاختيار عميل مرتبط بالشراء.',
        'warehouse_keeper' => 'الاستلامات والتحويلات تحتاج صلاحيات Purchasing أو Stock Transfers. ترحيل الحركات يتطلب <code>inventory.post</code> منفصلًا، والموافقات ليست لكل موظف مستودع.',
        'branch_manager' => 'صلاحيات القراءة والتقارير لا تمنح الاعتماد أو الترحيل أو المرتجع أو العكس؛ أضفها صراحةً عند تفويض الادارة.',
        'inventory_manager' => 'تكلفة المخزون وتعديلاته تنفصل عن العرض؛ <code>inventory.post</code> و<code>view_cost</code> حساسان ويجب منحهما حسب المهمة.',
        'purchasing_officer' => 'إنشاء أمر الشراء مختلف عن اعتماده؛ إنشاء فاتورة المورد وترحيلها ودفعها وعكس الدفع حقوق منفصلة.',
        'sales_officer' => 'إنشاء أمر المبيعات وتسليماته وفواتيره لا يشمل الاعتماد أو الترحيل أو المرتجعات/الإشعارات الدائنة أو المدفوعات.',
        'accountant' => 'العرض لا يعني الترحيل. اعرض حسابات الخزينة ثم أضف drafts/create وpost/transfer/reverse وحسابات بنوك أو صناديق منفردة حسب المهمة.',
        'reports_viewer' => 'كل تقرير له بوابة إضافية: المبيعات تحتاج عرض الفواتير والإشعارات الدائنة، المخزون يحتاج الأرصدة والحركات، نقطة البيع تحتاج pos.view، الخزينة تحتاج عرض الحسابات.',
        default => 'تضاف الاعتماديات حسب المهمة الفعلية.',
    };
    $html .= '</p>';
    $html .= '<h2>صلاحيات مقيدة</h2><p>';
    $html .= match ($slug) {
        'cashier' => 'لا تمنح المديريات الحساسة: inventory.post، sales.approve، payments.post/refund.post، treasury.post/reverse، backup.restore أو إدارة المستخدمين.',
        'warehouse_keeper' => 'لا تمنح الاعتماد العام للتحويلات أو ترحيل الفواتير أو المدفوعات أو الخزينة أو النسخ الاحتياطي.',
        'branch_manager' => 'لا تمنح إنشاء أو تنزيل النسخ، أو إدارة المستخدمين والصلاحيات، أو ترحيل الخزينة أو العكس الافتراضي.',
        'inventory_manager' => 'لا تمنح إدارة المستخدمين أو النسخ الاحتياطي أو المشتريات أو الخزينة ما لم تكن مسؤولية عمل إضافية موثقة.',
        'purchasing_officer' => 'لا تمنح الاعتماد والترحيل والانسحاب المالي للعكس لنفس الشخص ما أمكن فصلها.',
        'sales_officer' => 'لا تمنح اعتماد المرتجعات أو الترحيل المالي أو العكس أو إدارة المستخدمين افتراضيًا.',
        'accountant' => 'لا تمنح الصلاحيات الإدارية أو النسخ الاحتياطي أو إدارة المستخدمين، ولا عرض التكلفة أو الأسعار بالتزامن دون حاجة عمل.',
        'reports_viewer' => 'لا تمنح إنشاء أو تحديث أو ترحيل أو تصدير المعاملات أو إدارة النسخ الاحتياطي.',
        default => 'طبق أقل امتياز.',
    };
    $html .= '</p><div class="footer">Fox &amp; Hema ERP · '.$roleNames[$slug].'</div></section>';
}

$html .= '<h1>مصفوفة الأدوار المقروءة بسرعة</h1><ul>'
    .'<li><strong>أمين صندوق:</strong> POS مطلوب؛ المبيعات والمخزون عبر سياق POS؛ عمل عميل اختياري؛ الخزينة للدرج فقط.</li>'
    .'<li><strong>مسؤول مستودع:</strong> مخزون قراءة وترحيل اختياري؛ شراء واستلامات؛ لا خزانة افتراضية.</li>'
    .'<li><strong>مدير فرع:</strong> POS ومبيعات ومخزون وتقارير؛ الاعتماد اختياري منفصل.</li>'
    .'<li><strong>مدير مخزون:</strong> المخزون والتقارير والتحويلات والتوزيعات؛ الاعتماد والترحيل والتكلفة اختيارية وفق المهمة.</li>'
    .'<li><strong>مسؤول مشتريات:</strong> الموردون والمشتريات والاستلامات والفواتير؛ مدفوعات الموردين والتقارير إضافات اختيارية.</li>'
    .'<li><strong>مسؤول مبيعات:</strong> أوامر وتسليمات وفواتير؛ ترحيل أو اعتماد أو استرداد إضافات منفصلة.</li>'
    .'<li><strong>محاسب:</strong> عرض المبيعات والمشتريات والمدفوعات والخزينة؛ الترحيل والعكس والتحويلات صلاحيات منفصلة.</li>'
    .'<li><strong>مطلع تقارير:</strong> التقارير والتصنيفات الفرعية فقط في المواقع المصرح بها.</li>'
    .'</ul>';

$html .= '<h1>الحفاظ على عزل الفروع والمستودع</h1><ul>'
    .'<li>أنشئ للفرد دورًا لكل موقع أو دورًا بموقع محدد؛ لا تستخدم العضوية في فرع آخر لتجاوز السياق النشط.</li>'
    .'<li>الكاشير يعمل فقط في الفرع المُضاف إليه؛ الجهاز والورديه والدرج وطريقة الدفع يجب أن تنتمي لهذا الفرع.</li>'
    .'<li>مدير الفرع: فرع واحد فقط افتراضيًا، ويمنح نطاقًا إضافيًا فقط لمهام مشروطة.</li>'
    .'<li>المستودع المركزي للمخزن؛ مدير المخزون قد يحصل على مواقع فرع إضافية عند مسؤولية فعلية.</li>'
    .'<li>المحاسب يحصل على المواقع التي يراجعها فقط؛ <code>*view_all_locations</code> و<code>*operate_all_locations</code> لا تستخدم افتراضيًا.</li>'
    .'<li>الـ Super Admin يمكنه الوصول عالميًا، ويجب أن يكون حسابًا موثوقًا، ولا يُستخدم لعمليات يومية عادية.</li>'
    .'</ul>';

$html .= '<h1>النسخ الاحتياطي والاستعادة وأمنها</h1>';
$html .= $permissionTable(BackupPermissions::all());
$html .= '<p><strong>انشاء النسخة:</strong> يختلف عن التنزيل والحذف والاستعادة. مسؤول النسخ الاحتياطي يمكن أن يمتلك <code>backups.run</code> و<code>backups.verify</code> و<code>backups.view</code> دون download/delete/restore.</p>';
$html .= '<p><strong>التنزيل والحذف والاستعادة:</strong> خصصها للمالك أو مدير نظام موثوق منفصل، وتفصل طلب الاستعادة واعتمادها وتنفيذها إلى ثلاثة أشخاص إن أمكن عمليًا.</p>';
$html .= '<div class="danger note">التنفيذ العملي لا ينفذ نسخًا أو استعادة؛ بل يوثق الضوابط فقط. لا تمنح هذه صلاحيات لأمناء الصندوق أو موظفي المستودع أو المحاسبين افتراضيًا.</div>';

$html .= '<h1>قضايا الصلاحيات الموجودة في قوالب الأدوار</h1><ul>'
    .'<li>قالب الكاشير لا يضع صلاحيات Sales أو Inventory أو Payments افتراضيًا، وهو مناسب للبيع العادي؛ لكن اختيار عميل يحتاج <code>payments.allocations.create</code> الاختيارية وشراء في سياق POS لا يحتاج Actor permission إلى Sales بسبب كود السياق.</li>'
    .'<li>قالب مسؤول المبيعات لا يحدد ترحيل الفواتير أو اعتماد المرتجعات، وهو فصل جيد؛ بل يحتاج additions فقط عند تفويض العمل فعليًا.</li>'
    .'<li>قالب المحاسب يحدد عرض المدفوعات والمبيعات والمشتريات والخزينة؛ الصلاحيات المالية الاختيارية واسعة نسبيًا وقد تحتاج تفريق أشخاص/مواقع بدل جميعها دفعة واحدة.</li>'
    .'<li>قالب مسؤول المشتريات لا يحدد supplier view/create/update افتراضيًا رغم أن <code>supplier workflow</code> يتطلب Supplier privileges عند إدارة الموردين؛ لا يمنحه Template هذه الصلاحيات ما لم تُضف يدويًا.</li>'
    .'<li>قالب مسؤول المستودع لا يحدد <code>inventory.post</code> افتراضيًا، ولذلك استقبال واستلامات موثقة لن تترحل إلا بإضافة هذه الصلاحية الاختيارية وموافقة منفصلة.</li>'
    .'<li>لا يوجد قالب محدد رسمي للمالك/مدير عام أو مسؤول الوصول أو مدير النظام أو مسؤول النسخ الاحتياطي؛ يجب إنشاؤها كأدوار محددة لا كـ role template عامة واسعة.</li>'
    .'</ul>';

$html .= '<h1>المخزون الكامل للصلاحيات المسجلة</h1><p>إجمالي المفاتيح المصدرية الفعلية في هذا المخزون: '.count($inventoryPermissions).' مفتاحًا عبر '.count($modules).' وحدة مسجلة/مصنفة في السجل. المخزون التالي يجمع المفاتيح من ملفات Permission واختبارات السجل والترجمة الموجودة في المشروع.</p>';
$html .= '<ul class="permission-list">';
foreach ($inventoryPermissions as $permission) {
    [$classification] = $classify($permission);
    $module = $inventory[$permission];
    $html .= '<li><span class="box">□</span> <strong>'.$permissionLabel($ar, $permission).'</strong>'
        .' — <span dir="ltr">'.$permissionLabel($en, $permission).'</span>'
        .' — <code>'.$escape($permission).'</code>'
        .' — '.$escape($classification).' — '.$escape($modules[$module]).'</li>';
}
$html .= '</ul>';

$missingAr = [];
$missingEn = [];
foreach ($inventoryPermissions as $permission) {
    $arLabel = $permissionLabel($ar, $permission);
    $enLabel = $permissionLabel($en, $permission);
    if ($arLabel === $permission || $arLabel === 'permissions.'.str_replace('.', '.', $permission)) {
        $missingAr[] = $permission;
    }
    if ($enLabel === $permission || $enLabel === 'permissions.'.str_replace('.', '.', $permission)) {
        $missingEn[] = $permission;
    }
}
$html .= '<h1>ترجمات ناقصة أو غير متطابقة</h1>';
$html .= '<p>صلاحيات بلا تسمية عربية محددة: '.($missingAr === [] ? 'لا يوجد' : $escape(implode('، ', $missingAr))).'</p>';
$html .= '<p>صلاحيات بلا تسمية إنجليزية محددة: '.($missingEn === [] ? 'لا يوجد' : $escape(implode('، ', $missingEn))).'</p>';
$html .= '<p class="note">تمت مطابقة التصنيفات مع <code>lang/ar/permissions.php</code> و<code>lang/en/permissions.php</code>. لم يتم تعديل ملفات الترجمة أو المنطق.</p>';

$html .= '<h1>الملحق الفني ومرجع المصدر</h1><h2>أهم فحوصات التخويل</h2><ul>'
    .'<li><code>app/Modules/AccessManagement/Services/ModuleRegistry.php</code>: تسجيل الوحدات والمفاتيح وربطها وsuper_admin.</li>'
    .'<li><code>app/Modules/AccessManagement/Services/RoleTemplateCatalog.php</code>: القوالب والصلاحيات والمواقع المسموح بها.</li>'
    .'<li><code>app/Modules/AccessManagement/Services/ModuleAccess.php</code>: تفعيل الوحدة وربط المفتاح وتفويض المستخدم.</li>'
    .'<li><code>app/Modules/AccessManagement/Services/LocationContext.php</code>: عضوية الموقع والسياق النشط.</li>'
    .'<li><code>app/Modules/POS/Filament/Pages/PosTerminal.php</code>: <code>canAccess</code> و<code>authorizeCheckout</code> وعمليات Livewire.</li>'
    .'<li><code>app/Modules/POS/Services/PosAccess.php</code>: جلسة وورديه وجهاز ونطاق الفرع.</li>'
    .'<li><code>app/Modules/POS/Services/PosCheckoutService.php</code>: أمر مبيعات وتسليم وفاتورة ومدفوعات ومصالحة POS.</li>'
    .'<li><code>app/Modules/Sales/Services/SalesAccess.php</code>: POS context وقيود Sales/الفرع.</li>'
    .'<li><code>app/Modules/Payments/Services/PaymentsAccess.php</code>: وفحوصات Payments داخل سياق POS.</li>'
    .'<li><code>app/Modules/Inventory/Services/InventoryAccess.php</code>: <code>authorizePosDelivery</code> وفحص inventory.post وفعاليت المخزون.</li>'
    .'<li><code>app/Modules/BackupRestore/Services/BackupPermissions.php</code> و<code>BackupAccess.php</code>: مفاتيح النسخ والضوابط.</li>'
    .'</ul>';

$html .= '<h2>قيود التحقق</h2><ul>'
    .'<li>تم الفحص المصدر ثابتًا وسلوك POS عبر قراءة الكود؛ لم تُنفذ معاملات أو نسخ أو تغييرات على قاعدة البيانات.</li>'
    .'<li>لم يتم التحقق بصريًا من حساب ساكن أو تشغيل POS حقيقي أو خصائص قاعدة البيانات دون إعداد بيئة اختبار منفصلة.</li>'
    .'<li>أي 403 يحتاج استجابة فعلية من environment وتسجيل الخطأ ومؤتمر الطلب لتحديد أداة الاختيار التي سببتها، لأن Livewire update يعيد نفسها لعدة فحوصات داخلية.</li>'
    .'<li>لم تُعتبر قوالب الأدوار الموجودة ضمانًا كاملًا لوظيفة دور؛ هي نقطة بداية فقط.</li>'
    .'</ul>';

$html .= '<h2>قائمة تحقق قبول الموظف</h2><ol>'
    .'<li>الحساب نشط وليس مقيدًا من نافذة تغيير كلمة المرور.</li>'
    .'<li>عضوية الموقع صحيحة ونشطة وسياق الموقع يطابق الفرع/المستودع.</li>'
    .'<li>الوحدة المعنية مفعلة والمفتاح مربوط بها في السجل.</li>'
    .'<li>دور الموظف يحتوي على الصلاحيات الافتراضية فقط؛ تم اعتماد الاختيارية صراحةً.</li>'
    .'<li>أجريت قراءة وتجربة غير مالية؛ وأزيلت جميع صلاحيات العبور غير الضرورية.</li>'
    .'<li>لـPOS: الجلسة وV الجهاز والدرج وطريقة الدفع فعالة للنطاق نفسه.</li>'
    .'<li>تم توثيق استثناءات الاعتماد، العكس، والنسخ الاستعادة.</li>'
    .'</ol>';
$html .= '<div class="footer">Fox &amp; Hema ERP · دليل التكوين والأمان · انتهى المستند</div></body></html>';

$destination = __DIR__;
$htmlPath = $destination.DIRECTORY_SEPARATOR.'Fox-Hema-Roles-and-Permissions-Guide-AR.html';
file_put_contents($htmlPath, $html);

$pdfPath = $destination.DIRECTORY_SEPARATOR.'Fox-Hema-Roles-and-Permissions-Guide-AR.pdf';
$chromeCandidates = [
    getenv('ProgramFiles').'\\Google\\Chrome\\Application\\chrome.exe',
    getenv('ProgramFiles(x86)').'\\Google\\Chrome\\Application\\chrome.exe',
    getenv('LOCALAPPDATA').'\\Google\\Chrome\\Application\\chrome.exe',
];
$chrome = null;
foreach ($chromeCandidates as $candidate) {
    if (is_string($candidate) && $candidate !== '\\Google\\Chrome\\Application\\chrome.exe' && is_file($candidate)) {
        $chrome = $candidate;
        break;
    }
}
if ($chrome !== null) {
    $command = escapeshellarg($chrome).' --headless --disable-gpu --no-pdf-header-footer --print-to-pdf='.escapeshellarg($pdfPath).' '.escapeshellarg('file:///'.$htmlPath);
    exec($command, $output, $exitCode);
    if ($exitCode !== 0) {
        fwrite(STDERR, 'Chrome PDF rendering failed with exit code '.$exitCode.PHP_EOL);
        exit($exitCode);
    }
} else {
    fwrite(STDERR, 'Google Chrome was not found. The editable HTML was generated, but the PDF was not rebuilt.'.PHP_EOL);
    exit(2);
}

fwrite(STDOUT, 'Generated comprehensive Arabic guide: '.$pdfPath.PHP_EOL);
fwrite(STDOUT, 'Editable HTML: '.$htmlPath.PHP_EOL);
fwrite(STDOUT, 'Registered permission keys inventoried: '.count($inventoryPermissions).PHP_EOL);
