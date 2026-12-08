<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Single source of truth for roles and permissions (spec section 5).
 * Synced to the database by RolesAndPermissionsSeeder.
 */
final class Rbac
{
    public const SUPER_ADMIN = 'super_admin';

    /** @var array<string, string> permission => description (uz) */
    public const PERMISSIONS = [
        'dashboard.view' => "Dashboardni ko'rish",
        'organizations.view_all' => "Barcha tashkilotlar ma'lumotlarini ko'rish",

        'cable_lines.view' => "Kabel reyestrini ko'rish",
        'cable_lines.create' => "Kabel liniyasi qo'shish",
        'cable_lines.update' => 'Kabel liniyasi va uchastkalarini tahrirlash',
        'cable_lines.delete' => "Kabel liniyasini o'chirish (tarixsiz yozuvlar)",
        'cable_lines.view_financial' => "Moliyaviy maydonlarni ko'rish",
        'cable_lines.update_financial' => 'Moliyaviy maydonlarni tahrirlash',
        'cable_lines.edit_geometry' => 'Xaritada geometriyani chizish/tahrirlash, import',
        'metal_composition.manage' => 'Kabel turlari va rangli metall tarkibi (kg/m) qiymatlarini kiritish',
        'metal_composition.approve' => 'Rangli metall tarkibi qiymatlarini tasdiqlash',

        'incidents.view' => "O'g'irlik va kamomad hodisalarini ko'rish",
        'incidents.manage' => 'Hodisani qayd etish, tahrirlash va unga hujjat biriktirish',
        'incidents.verify' => "Hodisani tekshirish: o'g'irlikni hujjat asosida tasdiqlash, rad etish yoki qaytarish",

        'inspections.view' => "Inventarizatsiyani ko'rish",
        'inspections.manage' => "Inventarizatsiya topshirig'ini yaratish va natijalarni kiritish",
        'inspections.approve' => 'Inventarizatsiya natijasini tasdiqlash/qaytarish',

        'dismantling.view' => "Demontaj topshiriqlarini ko'rish",
        'dismantling.manage' => "Demontaj topshirig'ini yuritish (yaratish, holat, bajarilgan ish)",
        'dismantling.authorize' => 'Demontajga ruxsat berish va joyida qoldirish qarorini qayd etish',
        'approvals.record_safety' => 'Sanoat xavfsizligi/ekspluatatsiya kelishuvlarini qayd etish',
        'approvals.record_specialist' => "Murakkab uchastka mutaxassis ko'rigini qayd etish",

        'expenses.view' => "Demontaj xarajatlari va summalarni ko'rish",
        'expenses.manage' => 'Demontaj xarajatini kiritish, tahrirlash (qoralama) va tekshiruvga yuborish',
        'expenses.approve' => 'Demontaj xarajatini tasdiqlash yoki bekor qilish',
        'expense_dictionaries.manage' => "Xarajat toifalari va o'lchov birliklari spravochniklarini yuritish",

        'historical.view' => "Tarixiy demontaj reyestri va kabel qoldig'ini ko'rish",
        'historical.manage' => 'Tarixiy demontaj yozuvlarini kiritish va import qilish',
        'historical.approve' => 'Tarixiy demontaj yozuvlarini tasdiqlash, rad etish va qayta ko\'rib chiqish',

        'estimates.view' => "Demontaj smetalari va omborga topshirish prognozini ko'rish (summalar bilan)",
        'estimates.manage' => 'Demontaj smetasini tuzish, versiya va variant yaratish',
        'estimates.check_technical' => 'Smetada uzunlik, parallel kabellar va tarkibni tekshirish',
        'estimates.check_prices' => 'Smetada birlik narxlari va material baholarini tekshirish',
        'estimates.approve' => 'Smetani tasdiqlash yoki qaytarish',
        'decisions.manage' => "Smeta bo'yicha komissiya bayonnomasi va buyruq loyihasini tayyorlash, imzolangan nusxasini ro'yxatga olish",
        'material_prices.manage' => "Material narxlari ma'lumotnomasini yuritish (metall lomi, butun kabel): markaziy — kompaniya va istalgan MGQB uchun, MGQB — faqat o'zi uchun",

        'materials.view' => "Materiallar va omborni ko'rish",
        'materials.receive' => 'Materialni omborga qabul qilish',
        'materials.approve_discrepancy' => 'Material farqini tasdiqlash/rad etish',
        'warehouse.move' => 'Ombor harakati (topshirish, realizatsiya, utilizatsiya, tuzatish so\'rovi)',
        'warehouse.approve_adjustment' => 'Ombor tuzatishini tasdiqlash',

        'documents.view' => "Hujjatlarni ko'rish va yuklab olish",
        'documents.upload' => 'Hujjat yuklash',
        'documents.void' => 'Hujjatni bekor qilish',

        'reports.view' => "Hisobotlarni ko'rish",
        'reports.export' => 'Hisobotlarni eksport qilish',

        'alerts.view' => "Nomuvofiqliklarni ko'rish",
        'alerts.resolve' => "Nomuvofiqlikni ko'rib chiqish va yopish",
        'audit.view' => "Audit jurnalini ko'rish",

        'users.manage' => 'Foydalanuvchilarni boshqarish',
        'settings.manage' => 'Tizim sozlamalari va spravochniklar',
    ];

    /** @var array<string, array{label: string, permissions: list<string>|string}> */
    public const ROLES = [
        self::SUPER_ADMIN => [
            'label' => 'Super Admin',
            'permissions' => '*',
        ],
        'management' => [
            'label' => 'Markaziy apparat / rahbariyat',
            'permissions' => [
                'incidents.view', 'incidents.verify',
                'dashboard.view', 'organizations.view_all',
                'cable_lines.view', 'cable_lines.view_financial',
                'inspections.view', 'inspections.approve',
                'metal_composition.approve',
                'dismantling.view', 'dismantling.authorize',
                'expenses.view', 'expenses.approve',
                'historical.view', 'historical.approve',
                'estimates.view', 'estimates.manage', 'estimates.approve', 'decisions.manage',
                'materials.view', 'materials.approve_discrepancy', 'warehouse.approve_adjustment',
                'documents.view', 'documents.upload',
                'reports.view', 'reports.export',
                'alerts.view', 'alerts.resolve', 'audit.view',
            ],
        ],
        'at_service' => [
            'label' => 'AT xizmati',
            'permissions' => [
                'incidents.view', 'incidents.manage',
                'dashboard.view', 'organizations.view_all',
                'cable_lines.view', 'cable_lines.create', 'cable_lines.update', 'cable_lines.edit_geometry',
                'metal_composition.manage',
                'inspections.view', 'inspections.manage',
                'dismantling.view',
                'historical.view', 'historical.manage',
                'estimates.view', 'estimates.check_technical',
                'materials.view',
                'documents.view', 'documents.upload',
                'reports.view', 'reports.export',
                'alerts.view',
            ],
        ],
        'mgqb_manager' => [
            'label' => "MGQB mas'uli",
            'permissions' => [
                'incidents.view', 'incidents.manage',
                'dashboard.view',
                'cable_lines.view', 'cable_lines.create', 'cable_lines.update', 'cable_lines.edit_geometry',
                'metal_composition.manage',
                'inspections.view', 'inspections.manage',
                'dismantling.view', 'dismantling.manage',
                'expenses.view', 'expenses.manage',
                'historical.view', 'historical.manage',
                'estimates.view', 'estimates.manage', 'material_prices.manage', 'decisions.manage',
                'materials.view',
                'documents.view', 'documents.upload',
                'reports.view', 'reports.export',
                'alerts.view',
            ],
        ],
        'tech_commission' => [
            'label' => 'Texnik komissiya',
            'permissions' => [
                'incidents.view', 'incidents.manage', 'incidents.verify',
                'dashboard.view',
                'cable_lines.view',
                'inspections.view', 'inspections.manage', 'inspections.approve',
                'metal_composition.approve',
                'dismantling.view', 'approvals.record_specialist',
                'historical.view', 'historical.approve',
                'estimates.view', 'estimates.check_technical',
                'documents.view', 'documents.upload',
                'reports.view',
                'alerts.view',
            ],
        ],
        'safety' => [
            'label' => 'Ekspluatatsiya / sanoat xavfsizligi',
            'permissions' => [
                'incidents.view',
                'dashboard.view',
                'cable_lines.view',
                'inspections.view',
                'dismantling.view', 'approvals.record_safety',
                'documents.view', 'documents.upload',
                'alerts.view',
            ],
        ],
        'warehouse_keeper' => [
            'label' => 'Ombor moddiy javobgar shaxsi',
            'permissions' => [
                'dashboard.view',
                'cable_lines.view',
                'dismantling.view',
                'materials.view', 'materials.receive', 'warehouse.move',
                'documents.view', 'documents.upload',
            ],
        ],
        'accountant' => [
            'label' => 'Buxgalteriya',
            'permissions' => [
                'incidents.view',
                'dashboard.view', 'organizations.view_all',
                'cable_lines.view', 'cable_lines.view_financial', 'cable_lines.update_financial',
                'metal_composition.manage', 'metal_composition.approve',
                'dismantling.view',
                'expenses.view', 'expenses.manage', 'expenses.approve', 'expense_dictionaries.manage',
                'historical.view',
                'estimates.view', 'estimates.check_prices', 'material_prices.manage',
                'materials.view', 'materials.approve_discrepancy', 'warehouse.approve_adjustment',
                'documents.view', 'documents.upload',
                'reports.view', 'reports.export',
                'alerts.view',
            ],
        ],
        'auditor' => [
            'label' => "Auditor (faqat o'qish)",
            'permissions' => [
                'incidents.view',
                'dashboard.view', 'organizations.view_all',
                'cable_lines.view', 'cable_lines.view_financial',
                'inspections.view', 'dismantling.view', 'materials.view',
                'expenses.view', 'historical.view', 'estimates.view',
                'documents.view',
                'reports.view', 'reports.export',
                'alerts.view', 'audit.view',
            ],
        ],
    ];

    /** @return list<string> */
    public static function permissionsFor(string $role): array
    {
        $permissions = self::ROLES[$role]['permissions'] ?? [];

        return $permissions === '*' ? array_keys(self::PERMISSIONS) : $permissions;
    }

    public static function roleLabel(string $role): string
    {
        return self::ROLES[$role]['label'] ?? $role;
    }
}
