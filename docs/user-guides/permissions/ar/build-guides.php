<?php

declare(strict_types=1);

use App\Modules\AccessManagement\Services\RoleTemplateCatalog;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

$root = dirname(__DIR__, 4);
require $root.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'autoload.php';

$permissionTranslations = require $root.DIRECTORY_SEPARATOR.'lang'.DIRECTORY_SEPARATOR.'ar'.DIRECTORY_SEPARATOR.'permissions.php';
$translations = require $root.DIRECTORY_SEPARATOR.'lang'.DIRECTORY_SEPARATOR.'ar'.DIRECTORY_SEPARATOR.'role_templates.php';
$templates = RoleTemplateCatalog::definitions();
$destination = __DIR__;

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$text = static function (array $source, string $key) use ($escape): string {
    $value = $source;
    foreach (explode('.', $key) as $segment) {
        if (! is_array($value) || ! array_key_exists($segment, $value)) {
            throw new RuntimeException("Missing Arabic guide translation: {$key}");
        }
        $value = $value[$segment];
    }

    if (! is_string($value)) {
        throw new RuntimeException("Invalid Arabic guide translation: {$key}");
    }

    return $escape($value);
};
$permissionLabel = static function (string $permission) use ($permissionTranslations, $text): string {
    return $text($permissionTranslations, $permission);
};
$permissionList = static function (array $permissions) use ($permissionLabel, $text, $translations): string {
    if ($permissions === []) {
        return '<p class="note">'.$text($translations, 'guide.no_permissions').'</p>';
    }

    $items = array_map(static function (string $permission) use ($permissionLabel, $text): string {
        return '<li><span class="permission-label">'.$permissionLabel($permission).'</span>'
            .'<code dir="ltr">'.$text(['value' => $permission], 'value').'</code></li>';
    }, $permissions);

    return '<ul class="permission-list">'.implode('', $items).'</ul>';
};
$pageStyle = <<<'CSS'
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
.permission-list { margin: 0; padding-right: 6mm; }
.permission-list li { margin: 1.5mm 0; page-break-inside: avoid; }
.permission-label { display: block; font-weight: bold; }
code { display: inline-block; font-size: 8pt; color: #28415f; background: #eef2f7; padding: 0.5mm 1.5mm; direction: ltr; unicode-bidi: embed; }
ol, ul { padding-right: 7mm; }
li { margin: 1mm 0; }
table { width: 100%; border-collapse: collapse; }
th, td { border: 1px solid #d9e2ec; padding: 2.5mm; vertical-align: top; }
th { background: #eef3f8; color: #174b83; }
.role-block { page-break-inside: avoid; margin-bottom: 5mm; }
.footer { border-top: 1px solid #d9e2ec; color: #68778c; font-size: 8pt; margin-top: 8mm; padding-top: 2mm; }
.ltr { direction: ltr; unicode-bidi: embed; text-align: left; }
CSS;
$buildHtml = static function (string $title, string $body) use ($escape, $pageStyle): string {
    return '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>'.$escape($title)
        .'</title><style>'.$pageStyle.'</style></head><body>'.$body.'</body></html>';
};
$writeDocument = static function (string $filename, string $title, string $html) use ($destination): void {
    file_put_contents($destination.DIRECTORY_SEPARATOR.$filename.'.html', $html);
    $pdf = new Mpdf([
        'mode' => 'utf-8',
        'format' => 'A4',
        'directionality' => 'rtl',
        'default_font' => 'dejavusans',
        'autoScriptToLang' => true,
        'autoLangToFont' => true,
        'margin_top' => 15,
        'margin_bottom' => 16,
        'margin_left' => 14,
        'margin_right' => 14,
    ]);
    $pdf->SetTitle($title);
    $pdf->SetAuthor('Fox & Hema ERP');
    $pdf->WriteHTML($html);
    $pdf->Output($destination.DIRECTORY_SEPARATOR.$filename.'.pdf', Destination::FILE);
};
$listSection = static function (string $titleKey, array $permissionKeys) use ($text, $permissionList, $translations): string {
    return '<h2>'.$text($translations, 'guide.'.$titleKey).'</h2>'.$permissionList($permissionKeys);
};
$commonRequirements = static function () use ($text, $translations): string {
    $items = [
        'account_active', 'location_active', 'module_active', 'panel_entry',
    ];

    return '<ul>'.implode('', array_map(
        static fn (string $key): string => '<li>'.$text($translations, 'guide.'.$key).'</li>',
        $items,
    )).'</ul>';
};

foreach ($templates as $slug => $template) {
    $name = $text($translations, 'names.'.$slug);
    $title = $translations['guide']['administration_title'].' — '.$translations['names'][$slug];
    $locationTypes = array_map(
        static fn (string $type): string => $text($translations, 'location_types.'.$type),
        $template['location_types'],
    );
    $body = '<p class="eyebrow">Fox &amp; Hema ERP · دليل إدارة الوصول</p>'
        .'<h1>'.$name.'</h1>'
        .'<p class="lead">'.$text($translations, 'descriptions.'.$slug).'</p>'
        .'<div class="card"><strong>'.$text($translations, 'guide.role_description').':</strong> '
        .$text($translations, 'descriptions.'.$slug).'</div>'
        .$listSection('default_permissions', $template['permissions'])
        .'<h2>'.$text($translations, 'guide.optional_permissions').'</h2>'
        .$permissionList($template['optional'])
        .'<h2>'.$text($translations, 'guide.allowed_location_types').'</h2>'
        .'<p>'.implode(' · ', $locationTypes).'</p>'
        .'<h2>'.$text($translations, 'guide.location_assignment').'</h2>'
        .'<p>'.$text($translations, 'guide.role_examples.'.$slug).'</p>'
        .'<h2>'.$text($translations, 'guide.login_requirements').'</h2>'
        .$commonRequirements()
        .($slug === 'cashier' ? '<p class="note">'.$text($translations, 'guide.pos_branch').'</p>' : '')
        .'<h2>'.$text($translations, 'guide.configuration_steps').'</h2>'
        .'<p>'.$text($translations, 'guide.template_workflow').'</p>'
        .'<ol>'.implode('', array_map(
            static fn (string $key): string => '<li>'.$text($translations, 'guide.'.$key).'</li>',
            ['step_one', 'step_two', 'step_three', 'step_four', 'step_five'],
        )).'</ol>'
        .'<h2>'.$text($translations, 'guide.dependencies').'</h2>'
        .'<p>'.$text($translations, 'guide.dependency_rules').'</p>'
        .'<h2>'.$text($translations, 'guide.security_notes').'</h2>'
        .'<ul>'.implode('', array_map(
            static fn (string $key): string => '<li>'.$text($translations, 'guide.'.$key).'</li>',
            ['branch_isolation', 'cross_location', 'sensitive_default', 'super_admin', 'no_existing_changes'],
        )).'</ul>'
        .'<h2>'.$text($translations, 'guide.practical_example').'</h2>'
        .'<p><strong>'.$text($translations, 'guide.branches').'</strong> · '
        .'<strong>'.$text($translations, 'guide.warehouse').'</strong></p>'
        .'<p>'.$text($translations, 'guide.example_consolidated').'</p>'
        .'<div class="footer">Fox &amp; Hema ERP · دليل صلاحيات قابل للتحديث · '.$name.'</div>';

    $writeDocument($slug, $title, $buildHtml($title, $body));
}

$title = $translations['guide']['administration_title'];
$body = '<p class="eyebrow">Fox &amp; Hema ERP · إدارة المستخدمين والأدوار والمواقع</p>'
    .'<h1>'.$title.'</h1>'
    .'<p class="lead">'.$text($translations, 'guide.introduction').'</p>'
    .'<h2>'.$text($translations, 'guide.login_requirements').'</h2>'
    .$commonRequirements()
    .'<p class="note">'.$text($translations, 'guide.pos_branch').'</p>'
    .'<h2>'.$text($translations, 'guide.configuration_steps').'</h2>'
    .'<p>'.$text($translations, 'guide.template_workflow').'</p>'
    .'<ol>'.implode('', array_map(
        static fn (string $key): string => '<li>'.$text($translations, 'guide.'.$key).'</li>',
        ['step_one', 'step_two', 'step_three', 'step_four', 'step_five'],
    )).'</ol>'
    .'<h2>'.$text($translations, 'guide.dependencies').'</h2>'
    .'<p>'.$text($translations, 'guide.dependency_rules').'</p>'
    .'<h2>'.$text($translations, 'guide.practical_example').'</h2>'
    .'<p><strong>'.$text($translations, 'guide.branches').'</strong> · '
    .'<strong>'.$text($translations, 'guide.warehouse').'</strong></p>'
    .'<p>'.$text($translations, 'guide.example_consolidated').'</p>';

foreach ($templates as $slug => $template) {
    $name = $text($translations, 'names.'.$slug);
    $body .= '<section class="role-block"><h2>'.$name.'</h2>'
        .'<p>'.$text($translations, 'descriptions.'.$slug).'</p>'
        .'<h3>'.$text($translations, 'guide.default_permissions').'</h3>'
        .$permissionList($template['permissions'])
        .'<h3>'.$text($translations, 'guide.optional_permissions').'</h3>'
        .$permissionList($template['optional'])
        .'<p><strong>'.$text($translations, 'guide.allowed_location_types').':</strong> '
        .implode(' · ', array_map(
            static fn (string $type): string => $text($translations, 'location_types.'.$type),
            $template['location_types'],
        )).'</p>'
        .'<p><strong>'.$text($translations, 'guide.role_example').':</strong> '
        .$text($translations, 'guide.role_examples.'.$slug).'</p></section>';
}

$body .= '<h2>'.$text($translations, 'guide.security_notes').'</h2>'
    .'<ul>'.implode('', array_map(
        static fn (string $key): string => '<li>'.$text($translations, 'guide.'.$key).'</li>',
        ['branch_isolation', 'cross_location', 'sensitive_default', 'super_admin', 'no_existing_changes'],
    )).'</ul>'
    .'<div class="footer">Fox &amp; Hema ERP · دليل الإدارة الموحد للصلاحيات</div>';
$writeDocument('administration-guide', $title, $buildHtml($title, $body));

fwrite(STDOUT, 'Generated '.(count($templates) + 1).' Arabic PDF guides and editable HTML sources in '.$destination.PHP_EOL);
