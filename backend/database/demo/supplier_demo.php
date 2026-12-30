<?php

// Presentation data for the supplier module: realistic Tanzanian school suppliers with every field
// filled, bills in every state, payments (with withholding tax and EFD numbers), goods received
// into stock, documents (some expiring / expired) and small placeholder PDFs for invoice copies.
//
// Run with:  php artisan suppliers:seed-demo <school-slug>
// Idempotent by supplier name: a supplier that already exists is left alone.
// All money goes through SupplierLedger, so balances always equal bills minus payments.

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\GoodsReceipt;
use App\Models\InventoryItem;
use App\Models\School;
use App\Models\SchoolNotification;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierDocument;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Services\Suppliers\GoodsReceiptService;
use App\Services\Suppliers\SupplierLedger;
use App\Services\Suppliers\SupplierNotifier;
use App\Services\Suppliers\SupplierNumbering;
use App\Services\Suppliers\SupplierSettings;
use App\Services\Suppliers\SupplierSetup;
use App\Services\Suppliers\SupplierTax;
use App\Services\TenancyManager;
use App\Support\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

$slug = $demoSchoolSlug ?? null;
$school = $slug ? School::where('slug', $slug)->first() : null;
if (! $school) {
    echo "School not found\n";

    return;
}
if ($school->is_provisioned) {
    app(TenancyManager::class)->initialize($school);
} else {
    app()->instance('active_school', $school);
}
// Rows record who made them; in a shared (non-tenant) database that column cannot be empty.
// (A school's own database has its own staff table; there the actor is simply left empty.)
$owner = $accountant = null;
if (! Tenant::active()) {
    $owner = User::role('admin')->where('school_id', $school->id)->first() ?? User::role('superadmin')->first();
    $accountant = User::role('accountant')->where('school_id', $school->id)->first();
}
if ($owner) {
    auth()->setUser($owner);
}
$ledger = app(SupplierLedger::class);
$grns = app(GoodsReceiptService::class);
$sid = fn (array $a) => Tenant::stripSchoolId($a + ['school_id' => $school->id]);
$day = fn (int $ago) => now()->subDays($ago)->toDateString();
$cents = fn ($tzs) => (int) round($tzs * 100);

// Payments are recorded as already-approved history; the approval limit is restored afterwards.
$originalLimit = SupplierSettings::get('payment_approval_limit_cents');
if ($originalLimit >= 10 ** 12) {
    // left over from an interrupted earlier run
    $originalLimit = SupplierSettings::DEFAULTS['payment_approval_limit_cents'];
}
SupplierSettings::save(['payment_approval_limit_cents' => 10 ** 12]);

// ── helpers ──────────────────────────────────────────────────────────────────
$expenseCategory = function (string $name, string $type = 'operational') use ($sid) {
    $c = ExpenseCategory::where('name', $name)->first();

    return $c ?: ExpenseCategory::create($sid(['name' => $name, 'type' => $type]));
};
$stockItem = function (string $name, string $unit, int $reorder, int $unitCostTzs) use ($sid, $cents) {
    $i = InventoryItem::where('name', $name)->where('type', 'consumable')->first();

    return $i ?: InventoryItem::create($sid([
        'type' => 'consumable', 'name' => $name, 'unit' => $unit, 'quantity' => 0,
        'reorder_level' => $reorder, 'unit_cost_cents' => $cents($unitCostTzs), 'is_active' => true,
    ]));
};
$placeholderPdf = function (string $folder, string $file, string $title, array $lines) use ($school) {
    $html = '<html><body style="font-family: Helvetica, sans-serif; font-size: 12px; padding: 30px;">'
        .'<h2 style="margin:0 0 6px">'.e($title).'</h2><hr>'
        .implode('', array_map(fn ($l) => '<p style="margin:4px 0">'.e($l).'</p>', $lines))
        .'<p style="margin-top:30px;color:#777">Sample document for demonstration — '.e($school->name).'</p></body></html>';
    $path = "$folder/$file.pdf";
    Storage::disk('public')->put($path, Pdf::loadHTML($html)->setPaper('a5')->output());

    return $path;
};

$categories = SupplierSetup::categories()->keyBy('key');
$expCat = [
    'stationery' => $expenseCategory('Stationery & Office'),
    'food' => $expenseCategory('Food & Kitchen'),
    'repairs' => $expenseCategory('Repairs & Maintenance'),
    'construction' => $expenseCategory('Construction & Capital Works', 'capital'),
    'uniforms' => $expenseCategory('Uniforms & Sports'),
    'books' => $expenseCategory('Books & Learning Materials'),
    'fuel' => $expenseCategory('Fuel & Transport'),
    'utilities' => $expenseCategory('Utilities'),
    'cleaning' => $expenseCategory('Cleaning & Security'),
    'ict' => $expenseCategory('ICT & Equipment'),
    'professional' => $expenseCategory('Professional Fees'),
];

$stock = [
    'chalk' => $stockItem('Chalk (boxes of 100)', 'box', 20, 3500),
    'exbooks' => $stockItem('Exercise books 96 pages', 'dozen', 40, 14000),
    'paper' => $stockItem('Printer paper A4 (ream)', 'ream', 30, 12500),
    'markers' => $stockItem('Whiteboard markers', 'pack', 15, 9000),
    'maize' => $stockItem('Maize flour (50kg bag)', 'bag', 10, 95000),
    'rice' => $stockItem('Rice (50kg bag)', 'bag', 8, 185000),
    'beans' => $stockItem('Beans (50kg bag)', 'bag', 6, 210000),
    'oil' => $stockItem('Cooking oil (20L)', 'jerrycan', 5, 98000),
    'soap' => $stockItem('Detergent soap (carton)', 'carton', 6, 64000),
    'jik' => $stockItem('Disinfectant 5L', 'bottle', 12, 14500),
    'textbook' => $stockItem('Mathematics textbook Std 5', 'copy', 60, 9500),
];

// ── the suppliers ────────────────────────────────────────────────────────────
// bills: [no, days_ago, category, items [[desc, qty, unit, unit price TZS, stock key|null]],
//         end: paid|part|open|pending|rejected|cancelled, pay: [[days_ago, pct, method, ref, efd]], receive: bool]
$suppliers = [
    [
        'name' => 'Mwanza Stationers & Office Supplies Ltd', 'category' => 'stationery',
        'contact' => 'Grace Mushi', 'title' => 'Sales Manager', 'phone' => '+255 713 482 190', 'alt' => '+255 028 250 3341',
        'email' => 'sales@mwanzastationers.co.tz', 'address' => 'Plot 118, Kenyatta Road, Mwanza CBD', 'region' => 'Mwanza', 'district' => 'Nyamagana',
        'tin' => '112-458-306', 'vrn' => '40-018842-K', 'reg' => 'BRELA-MWZ-2014-18842', 'vat' => true, 'wht' => 'goods',
        'bank' => 'NMB Bank', 'bankname' => 'Mwanza Stationers & Office Supplies Ltd', 'bankno' => '2041500387',
        'mobile' => ['tigo_pesa', '+255 713 482 190', 'Mwanza Stationers Ltd'], 'method' => 'bank',
        'terms' => 30, 'limit' => 6000000, 'opening' => 0, 'rating' => 5,
        'notes' => 'Main stationery supplier since 2019. Delivers to school within 2 days. Gives 5% off orders above TZS 3m.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-112-458-306', -1400, null],
            ['business_licence', 'Business Licence 2026', 'BL/MWZ/2026/04417', -300, 65],
            ['tax_clearance', 'Tax Clearance Certificate', 'TCC/2026/MWZ/7781', -120, 12],
            ['contract', 'Annual Supply Agreement', 'SA/2026/003', -200, 165],
        ],
        'bills' => [
            ['MS-24071', 96, 'stationery', [['Exercise books 96 pages', 60, 'dozen', 14000, 'exbooks'], ['Printer paper A4 (ream)', 40, 'ream', 12500, 'paper']], 'paid', [[70, 100, 'bank', 'NMB-TRF-884120', 'EFD-0098124']], true],
            ['MS-24133', 52, 'stationery', [['Whiteboard markers', 30, 'pack', 9000, 'markers'], ['Chalk (boxes of 100)', 50, 'box', 3500, 'chalk']], 'part', [[30, 60, 'bank', 'NMB-TRF-901552', 'EFD-0101377']], true],
            ['MS-24188', 12, 'stationery', [['Printer paper A4 (ream)', 60, 'ream', 12500, 'paper'], ['Exercise books 96 pages', 30, 'dozen', 14000, 'exbooks']], 'open', [], true],
            ['MS-24196', 3, 'stationery', [['Marking pens (box)', 20, 'box', 18000, null], ['Staplers heavy duty', 6, 'piece', 22000, null]], 'pending', [], false],
        ],
    ],
    [
        'name' => 'Lake Zone Fresh Foods', 'category' => 'food',
        'contact' => 'Joseph Kisanga', 'title' => 'Proprietor', 'phone' => '+255 754 220 618', 'alt' => '+255 765 220 619',
        'email' => 'orders@lakezonefoods.co.tz', 'address' => 'Soko Kuu Market, Block C, Mwanza', 'region' => 'Mwanza', 'district' => 'Ilemela',
        'tin' => '108-772-915', 'vrn' => '', 'reg' => 'BRELA-MWZ-2017-30621', 'vat' => false, 'wht' => 'goods',
        'bank' => 'CRDB Bank', 'bankname' => 'Joseph Kisanga t/a Lake Zone Fresh Foods', 'bankno' => '0152847761300',
        'mobile' => ['mpesa', '+255 754 220 618', 'Joseph Kisanga'], 'method' => 'mpesa',
        'terms' => 14, 'limit' => 5000000, 'opening' => 0, 'rating' => 4,
        'notes' => 'Weekly deliveries of maize, rice and beans for the school kitchen. Prices change with the season — confirm before large orders.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-108-772-915', -1100, null],
            ['business_licence', 'Business Licence 2026', 'BL/MWZ/2026/09152', -280, 85],
            ['insurance', 'Delivery Vehicle Insurance', 'INS/TZ/2026/55120', -330, 35],
        ],
        'bills' => [
            ['LZ-1187', 88, 'food', [['Maize flour (50kg bag)', 30, 'bag', 95000, 'maize'], ['Rice (50kg bag)', 12, 'bag', 185000, 'rice'], ['Beans (50kg bag)', 8, 'bag', 210000, 'beans']], 'paid', [[78, 100, 'mpesa', 'MP260718.1420.A81233', '']], true],
            ['LZ-1226', 58, 'food', [['Maize flour (50kg bag)', 30, 'bag', 95000, 'maize'], ['Cooking oil (20L)', 10, 'jerrycan', 98000, 'oil']], 'paid', [[48, 100, 'mpesa', 'MP260818.0910.C55012', '']], true],
            ['LZ-1264', 29, 'food', [['Rice (50kg bag)', 14, 'bag', 185000, 'rice'], ['Beans (50kg bag)', 8, 'bag', 210000, 'beans'], ['Maize flour (50kg bag)', 25, 'bag', 95000, 'maize']], 'part', [[15, 50, 'mpesa', 'MP260921.1655.F20987', '']], true],
            ['LZ-1291', 6, 'food', [['Maize flour (50kg bag)', 30, 'bag', 95000, 'maize'], ['Cooking oil (20L)', 8, 'jerrycan', 98000, 'oil']], 'open', [], true],
        ],
    ],
    [
        'name' => 'Imara Builders & Contractors', 'category' => 'construction',
        'contact' => 'Eng. Peter Lwambano', 'title' => 'Managing Director', 'phone' => '+255 784 905 331', 'alt' => '+255 22 277 4410',
        'email' => 'info@imarabuilders.co.tz', 'address' => 'Plot 22, Block F, Nyakato, Mwanza', 'region' => 'Mwanza', 'district' => 'Nyamagana',
        'tin' => '104-390-228', 'vrn' => '40-009761-B', 'reg' => 'CRB/CLASS-IV/2019/0786', 'vat' => true, 'wht' => 'services',
        'bank' => 'CRDB Bank', 'bankname' => 'Imara Builders & Contractors Ltd', 'bankno' => '0150311948700',
        'mobile' => ['airtel_money', '+255 784 905 331', 'Peter Lwambano'], 'method' => 'bank',
        'terms' => 30, 'limit' => 40000000, 'opening' => 0, 'rating' => 4,
        'notes' => 'Registered Class IV contractor (CRB). Built the new classroom block and does roof and plumbing repairs. Always request a site-visit report with the invoice.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-104-390-228', -1600, null],
            ['business_licence', 'Contractor Registration (CRB)', 'CRB/CLASS-IV/2019/0786', -500, 230],
            ['tax_clearance', 'Tax Clearance Certificate', 'TCC/2026/MWZ/5532', -150, -20],
            ['contract', 'Classroom Block Contract', 'CT/2026/002', -140, 400],
            ['insurance', 'Contractors All-Risk Insurance', 'CAR/2026/77412', -90, 275],
        ],
        'bills' => [
            ['IB-0312', 118, 'construction', [['Classroom block — foundation and walling (phase 1)', 1, 'lump sum', 18500000, null]], 'paid', [[100, 100, 'bank', 'CRDB-TRF-120045', 'EFD-0044120']], false],
            ['IB-0341', 64, 'construction', [['Classroom block — roofing and ceiling (phase 2)', 1, 'lump sum', 12800000, null]], 'part', [[40, 50, 'bank', 'CRDB-TRF-120981', 'EFD-0045377']], false],
            ['IB-0358', 21, 'repairs', [['Dormitory roof leak repairs', 1, 'lump sum', 2400000, null], ['Plumbing — washroom block', 1, 'lump sum', 1650000, null]], 'open', [], false],
        ],
    ],
    [
        'name' => 'Kijana Uniforms & Sportswear', 'category' => 'uniforms',
        'contact' => 'Neema Barongo', 'title' => 'Director', 'phone' => '+255 765 118 402', 'alt' => '+255 719 118 403',
        'email' => 'neema@kijanauniforms.co.tz', 'address' => 'Mkuyuni Street, Behind Rock City Mall, Mwanza', 'region' => 'Mwanza', 'district' => 'Nyamagana',
        'tin' => '115-206-481', 'vrn' => '40-021377-D', 'reg' => 'BRELA-MWZ-2018-22914', 'vat' => true, 'wht' => 'goods',
        'bank' => 'NBC Bank', 'bankname' => 'Kijana Uniforms & Sportswear Ltd', 'bankno' => '0111030482957',
        'mobile' => ['mpesa', '+255 765 118 402', 'Neema Barongo'], 'method' => 'bank',
        'terms' => 21, 'limit' => 8000000, 'opening' => 0, 'rating' => 4,
        'notes' => 'Makes school uniforms to our colour specification and PE kits. Lead time 3 weeks; order before the term starts.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-115-206-481', -900, null],
            ['business_licence', 'Business Licence 2026', 'BL/MWZ/2026/12009', -260, 105],
            ['contract', 'Uniform Supply Agreement', 'SA/2026/007', -110, 255],
        ],
        'bills' => [
            ['KU-0650', 80, 'uniforms', [['School shirts (white, assorted sizes)', 150, 'piece', 11500, null], ['School shorts / skirts (navy)', 150, 'piece', 14000, null]], 'paid', [[55, 100, 'bank', 'NBC-TRF-330218', 'EFD-0211009']], false],
            ['KU-0702', 24, 'uniforms', [['PE kits (house colours)', 120, 'set', 18500, null], ['Football jerseys', 22, 'piece', 16000, null]], 'open', [], false],
        ],
    ],
    [
        'name' => 'Elimu Bora Books Distributors', 'category' => 'books',
        'contact' => 'Hamisi Chuwa', 'title' => 'Accounts Officer', 'phone' => '+255 622 774 015', 'alt' => '+255 22 218 6620',
        'email' => 'accounts@elimubora.co.tz', 'address' => 'Samora Avenue, Mansfield House, Dar es Salaam', 'region' => 'Dar es Salaam', 'district' => 'Ilala',
        'tin' => '101-883-540', 'vrn' => '40-003925-H', 'reg' => 'BRELA-DSM-2011-04126', 'vat' => true, 'wht' => 'goods',
        'bank' => 'CRDB Bank', 'bankname' => 'Elimu Bora Books Distributors Ltd', 'bankno' => '0150220419800',
        'mobile' => ['tigo_pesa', '+255 622 774 015', 'Elimu Bora Books'], 'method' => 'bank',
        'terms' => 45, 'limit' => 15000000, 'opening' => 3200000, 'rating' => 5,
        'notes' => 'Authorised distributor of approved primary-school textbooks. Opening balance is the unpaid 2025 term-3 order carried forward.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-101-883-540', -2000, null],
            ['business_licence', 'Business Licence 2026', 'BL/DSM/2026/00731', -240, 125],
            ['tax_clearance', 'Tax Clearance Certificate', 'TCC/2026/DSM/1190', -100, 265],
            ['contract', 'Distribution Agreement', 'DA/2025/011', -380, 350],
        ],
        'bills' => [
            ['EB-90412', 70, 'books', [['Mathematics textbook Std 5', 200, 'copy', 9500, 'textbook'], ['Kiswahili reader Std 3', 180, 'copy', 7800, null], ['English course book Std 4', 160, 'copy', 11200, null]], 'part', [[45, 70, 'bank', 'CRDB-TRF-221903', 'EFD-0317755']], true],
            ['EB-90587', 14, 'books', [['Science atlas (class set)', 12, 'set', 85000, null]], 'open', [], false],
        ],
    ],
    [
        'name' => 'Victoria Fuel & Transport Services', 'category' => 'fuel_transport',
        'contact' => 'Said Mwinyi', 'title' => 'Station Manager', 'phone' => '+255 713 660 295', 'alt' => '+255 689 660 296',
        'email' => 'victoriafuel@gmail.com', 'address' => 'Kirumba Road, Opposite Kirumba Market, Mwanza', 'region' => 'Mwanza', 'district' => 'Ilemela',
        'tin' => '119-054-772', 'vrn' => '40-026418-F', 'reg' => 'BRELA-MWZ-2015-27730', 'vat' => true, 'wht' => 'goods',
        'bank' => 'Stanbic Bank', 'bankname' => 'Victoria Fuel & Transport Services', 'bankno' => '9120005338214',
        'mobile' => ['airtel_money', '+255 689 660 296', 'Victoria Fuel Station'], 'method' => 'cash',
        'terms' => 7, 'limit' => 2000000, 'opening' => 0, 'rating' => 3,
        'notes' => 'School bus and generator diesel on a 7-day account. Fuel slips must be signed by the driver and the bursar.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-119-054-772', -1000, null],
            ['business_licence', 'Petroleum Retail Licence (EWURA)', 'EWURA/RTL/2026/0392', -310, 54],
        ],
        'bills' => [
            ['VF-5521', 40, 'fuel', [['Diesel — school bus', 700, 'litre', 3100, null]], 'paid', [[33, 100, 'cash', 'CASH-RCPT-6671', 'EFD-0883001']], false],
            ['VF-5590', 9, 'fuel', [['Diesel — school bus', 620, 'litre', 3180, null], ['Diesel — generator', 150, 'litre', 3180, null]], 'open', [], false],
        ],
        // fuel bought over the counter and paid at once (not on the account)
        'cash_expenses' => [[26, 'Diesel — generator (cash purchase)', 'fuel', 310000, 'FS-20418'], [19, 'Petrol — headmaster car (cash purchase)', 'fuel', 180000, 'FS-20573']],
    ],
    [
        'name' => 'Ziwa Power & Electrical Solutions', 'category' => 'utilities',
        'contact' => 'Frank Massawe', 'title' => 'Technical Lead', 'phone' => '+255 786 330 147', 'alt' => '+255 754 330 148',
        'email' => 'support@ziwapower.co.tz', 'address' => 'Igogo Industrial Area, Plot 9, Mwanza', 'region' => 'Mwanza', 'district' => 'Nyamagana',
        'tin' => '121-309-664', 'vrn' => '40-030215-M', 'reg' => 'BRELA-MWZ-2020-33018', 'vat' => true, 'wht' => 'services',
        'bank' => 'NMB Bank', 'bankname' => 'Ziwa Power & Electrical Solutions Ltd', 'bankno' => '2043908814',
        'mobile' => ['mpesa', '+255 786 330 147', 'Ziwa Power Ltd'], 'method' => 'mpesa',
        'terms' => 14, 'limit' => 3000000, 'opening' => 850000, 'rating' => 4,
        'notes' => 'Electrical installations, solar backup for the computer lab and generator servicing. Opening balance is an unpaid wiring job from last year.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-121-309-664', -700, null],
            ['business_licence', 'Electrical Contractor Licence (ERB)', 'ERB/EC/2026/0148', -280, 82],
            ['insurance', 'Public Liability Insurance', 'PLI/2026/33109', -100, 8],
        ],
        'bills' => [
            ['ZP-0204', 47, 'repairs', [['Solar backup system — computer lab', 1, 'system', 4200000, null], ['Installation and wiring', 1, 'lump sum', 650000, null]], 'paid', [[30, 100, 'mpesa', 'MP260920.1105.K77412', 'EFD-0560233']], false],
            ['ZP-0231', 11, 'repairs', [['Generator service and oil change', 1, 'job', 480000, null], ['Replacement distribution board', 1, 'piece', 760000, null]], 'open', [], false],
        ],
    ],
    [
        'name' => 'Safi Cleaning & Security Services', 'category' => 'cleaning_security',
        'contact' => 'Rehema Kassim', 'title' => 'Operations Manager', 'phone' => '+255 717 402 886', 'alt' => '+255 28 250 7712',
        'email' => 'operations@saficlean.co.tz', 'address' => 'Nyerere Road, Building 14, Mwanza', 'region' => 'Mwanza', 'district' => 'Nyamagana',
        'tin' => '117-640-239', 'vrn' => '40-024502-C', 'reg' => 'BRELA-MWZ-2016-25417', 'vat' => true, 'wht' => 'services',
        'bank' => 'CRDB Bank', 'bankname' => 'Safi Cleaning & Security Services Ltd', 'bankno' => '0150477530200',
        'mobile' => ['tigo_pesa', '+255 717 402 886', 'Safi Cleaning Ltd'], 'method' => 'bank',
        'terms' => 30, 'limit' => 4000000, 'opening' => 0, 'rating' => 4,
        'notes' => 'Monthly retainer: 4 cleaners and 3 night guards (licensed by the Police Private Security Regulatory Unit). Also sells cleaning supplies.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-117-640-239', -1300, null],
            ['business_licence', 'Private Security Licence', 'PSRU/2026/MWZ/0215', -330, 36],
            ['contract', 'Cleaning & Guarding Contract', 'CT/2026/005', -230, 135],
            ['insurance', 'Employer Liability Insurance', 'ELI/2026/21870', -150, 215],
        ],
        'bills' => [
            ['SC-3340', 85, 'cleaning', [['Cleaning and guarding retainer — month 1', 1, 'month', 2350000, null], ['Detergent soap (carton)', 6, 'carton', 64000, 'soap']], 'paid', [[60, 100, 'bank', 'CRDB-TRF-445120', 'EFD-0720118']], true],
            ['SC-3391', 55, 'cleaning', [['Cleaning and guarding retainer — month 2', 1, 'month', 2350000, null]], 'paid', [[30, 100, 'bank', 'CRDB-TRF-446771', 'EFD-0724890']], false],
            ['SC-3442', 25, 'cleaning', [['Cleaning and guarding retainer — month 3', 1, 'month', 2350000, null], ['Disinfectant 5L', 24, 'bottle', 14500, 'jik']], 'open', [], true],
        ],
    ],
    [
        'name' => 'TechSmart ICT Solutions', 'category' => 'ict',
        'contact' => 'Daniel Ngowi', 'title' => 'Account Executive', 'phone' => '+255 755 903 276', 'alt' => '+255 22 245 9003',
        'email' => 'daniel.ngowi@techsmart.co.tz', 'address' => 'Mlimani City, Block B, Dar es Salaam', 'region' => 'Dar es Salaam', 'district' => 'Kinondoni',
        'tin' => '123-117-808', 'vrn' => '40-033690-J', 'reg' => 'BRELA-DSM-2019-41125', 'vat' => true, 'wht' => 'goods',
        'bank' => 'Stanbic Bank', 'bankname' => 'TechSmart ICT Solutions Ltd', 'bankno' => '9120007721459',
        'mobile' => ['mpesa', '+255 755 903 276', 'TechSmart ICT'], 'method' => 'bank',
        'terms' => 30, 'limit' => 10000000, 'opening' => 0, 'rating' => 5,
        'notes' => 'Supplied and supports the 20-seat computer lab, school Wi-Fi and the bursar\'s laptops. 12-month warranty on hardware.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-123-117-808', -800, null],
            ['business_licence', 'Business Licence 2026', 'BL/DSM/2026/05583', -270, 95],
            ['tax_clearance', 'Tax Clearance Certificate', 'TCC/2026/DSM/2260', -80, 285],
            ['contract', 'Support & Maintenance Agreement', 'SMA/2026/004', -170, 195],
        ],
        'bills' => [
            ['TS-7710', 105, 'ict', [['Desktop computers (i5, 8GB, 256GB SSD)', 10, 'piece', 1150000, null], ['Network switch 24-port', 2, 'piece', 480000, null], ['Wi-Fi access points', 4, 'piece', 265000, null]], 'paid', [[85, 100, 'bank', 'STB-TRF-770321', 'EFD-0930488']], false],
            ['TS-7805', 16, 'ict', [['Annual support and maintenance', 1, 'year', 3600000, null]], 'open', [], false],
        ],
    ],
    [
        'name' => 'Mushi & Associates Certified Auditors', 'category' => 'services',
        'contact' => 'CPA Anna Mushi', 'title' => 'Partner', 'phone' => '+255 713 288 440', 'alt' => '+255 22 211 4408',
        'email' => 'anna@mushiauditors.co.tz', 'address' => 'Ohio Street, Utalii House, Dar es Salaam', 'region' => 'Dar es Salaam', 'district' => 'Ilala',
        'tin' => '102-745-119', 'vrn' => '40-006284-A', 'reg' => 'NBAA/AF/2012/0371', 'vat' => true, 'wht' => 'services',
        'bank' => 'NMB Bank', 'bankname' => 'Mushi & Associates Certified Auditors', 'bankno' => '2012044718',
        'mobile' => ['mpesa', '+255 713 288 440', 'Anna Mushi'], 'method' => 'bank',
        'terms' => 30, 'limit' => 5000000, 'opening' => 0, 'rating' => 5,
        'notes' => 'External auditors (NBAA-registered). Annual statutory audit and the half-year review for the board.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-102-745-119', -1700, null],
            ['business_licence', 'NBAA Practising Certificate', 'NBAA/AF/2012/0371', -330, 35],
            ['contract', 'Audit Engagement Letter', 'EL/2026/001', -160, 205],
        ],
        'bills' => [
            ['MA-0092', 150, 'professional', [['Statutory audit — previous financial year', 1, 'engagement', 3800000, null]], 'paid', [[120, 100, 'bank', 'NMB-TRF-228014', 'EFD-0145002']], false],
            ['MA-0118', 34, 'professional', [['Half-year review and management letter', 1, 'engagement', 1500000, null]], 'part', [[20, 60, 'bank', 'NMB-TRF-229930', 'EFD-0147710']], false],
        ],
    ],
    [
        'name' => 'Kasi Mpya Printing Press', 'category' => 'stationery', 'status' => 'on_hold',
        'contact' => 'Baraka Mtui', 'title' => 'Owner', 'phone' => '+255 764 551 902', 'alt' => '+255 713 551 903',
        'email' => 'kasimpya.press@gmail.com', 'address' => 'Buzuruga, Near Buzuruga Stand, Mwanza', 'region' => 'Mwanza', 'district' => 'Ilemela',
        'tin' => '124-082-557', 'vrn' => '', 'reg' => 'BRELA-MWZ-2021-36804', 'vat' => false, 'wht' => 'goods',
        'bank' => 'NMB Bank', 'bankname' => 'Baraka Mtui t/a Kasi Mpya Printing Press', 'bankno' => '2048117722',
        'mobile' => ['mpesa', '+255 764 551 902', 'Baraka Mtui'], 'method' => 'mpesa',
        'terms' => 14, 'limit' => 1500000, 'opening' => 0, 'rating' => 2,
        'notes' => 'ON HOLD: last two report-card print runs were delivered late and with misprints. Do not place new orders until the owner reviews.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-124-082-557', -500, null],
            ['business_licence', 'Business Licence 2025', 'BL/MWZ/2025/20871', -520, -155],
        ],
        'bills' => [
            ['KM-0307', 45, 'stationery', [['Report cards (printed, full colour)', 800, 'piece', 2200, null]], 'rejected', [], false],
            ['KM-0322', 38, 'stationery', [['Exam booklets', 400, 'piece', 1800, null]], 'cancelled', [], false],
        ],
    ],
    [
        'name' => 'Mbeya Highlands Maize Traders', 'category' => 'food', 'status' => 'inactive',
        'contact' => 'Zakaria Mwakyusa', 'title' => 'Trader', 'phone' => '+255 752 618 774', 'alt' => '+255 685 618 775',
        'email' => 'zmwakyusa@yahoo.com', 'address' => 'Mwanjelwa Market, Mbeya', 'region' => 'Mbeya', 'district' => 'Mbeya Urban',
        'tin' => '110-936-402', 'vrn' => '', 'reg' => 'BRELA-MBY-2013-10958', 'vat' => false, 'wht' => 'goods',
        'bank' => 'NBC Bank', 'bankname' => 'Zakaria Mwakyusa', 'bankno' => '0161027733815',
        'mobile' => ['tigo_pesa', '+255 752 618 774', 'Zakaria Mwakyusa'], 'method' => 'tigo_pesa',
        'terms' => 7, 'limit' => 2000000, 'opening' => 0, 'rating' => 3,
        'notes' => 'Former maize supplier. Deactivated when we moved to Lake Zone Fresh Foods — transport cost from Mbeya was too high. Kept for the records.',
        'docs' => [
            ['tin_certificate', 'TIN Certificate', 'TIN-110-936-402', -1500, null],
        ],
        'bills' => [
            ['MH-0451', 140, 'food', [['Maize flour (50kg bag)', 40, 'bag', 92000, 'maize']], 'paid', [[128, 100, 'tigo_pesa', 'TP260504.1330.D44091', '']], true],
        ],
    ],
];

// ── create everything ────────────────────────────────────────────────────────
$made = 0;
$skipped = [];
$pendingBills = [];
$pendingPayments = [];

foreach ($suppliers as $s) {
    if (Supplier::where('name', $s['name'])->exists()) {
        $skipped[] = $s['name'];

        continue;
    }

    $supplier = Supplier::create($sid([
        'code' => SupplierNumbering::supplierCode(), 'status' => Supplier::STATUS_ACTIVE,
        'name' => $s['name'], 'supplier_category_id' => $categories[$s['category']]->id,
        'contact_name' => $s['contact'], 'contact_title' => $s['title'], 'phone' => $s['phone'], 'alt_phone' => $s['alt'],
        'email' => $s['email'], 'address' => $s['address'], 'region' => $s['region'], 'district' => $s['district'],
        'tin' => $s['tin'], 'vrn' => $s['vrn'] ?: null, 'business_reg_no' => $s['reg'],
        'vat_registered' => $s['vat'], 'wht_applicable' => true, 'wht_type' => $s['wht'],
        'bank_name' => $s['bank'], 'bank_account_name' => $s['bankname'], 'bank_account_number' => $s['bankno'],
        'mobile_money_provider' => $s['mobile'][0], 'mobile_money_number' => $s['mobile'][1], 'mobile_money_name' => $s['mobile'][2],
        'preferred_method' => $s['method'], 'payment_terms_days' => $s['terms'], 'credit_limit_cents' => $cents($s['limit']),
        'opening_balance_cents' => $cents($s['opening']), 'balance_cents' => $cents($s['opening']),
        'rating' => $s['rating'], 'notes' => $s['notes'],
    ]));

    foreach ($s['bills'] as [$no, $ago, $cat, $items, $end, $pays, $receive]) {
        $lines = array_map(fn ($i) => [
            'description' => $i[0], 'quantity' => $i[1], 'unit' => $i[2], 'unit_price_cents' => $cents($i[3]),
            'inventory_item_id' => $i[4] ? $stock[$i[4]]->id : null,
        ], $items);

        $bill = $ledger->createBill($supplier, [
            'bill_number' => $no, 'bill_date' => $day($ago), 'expense_category_id' => $expCat[$cat]->id,
            'notes' => null,
        ], $lines);

        // invoice copy
        $bill->update(['attachment_path' => $placeholderPdf('supplier-bills', 'demo-'.strtolower($no), 'Invoice '.$no, array_merge(
            ['From: '.$supplier->name, 'TIN: '.$supplier->tin, 'Date: '.$day($ago), ''],
            array_map(fn ($i) => $i[0].' — '.$i[1].' '.$i[2].' × TZS '.number_format($i[3]), $items),
            ['', 'Total (incl. VAT where applicable): TZS '.number_format($bill->total_cents / 100)],
        ))]);

        if ($end === 'rejected') {
            $ledger->rejectBill($bill, 'Prices on the invoice do not match the quotation. Please resubmit.');

            continue;
        }
        if ($end === 'pending') {
            $pendingBills[] = $bill;

            continue;
        }

        $ledger->approveBill($bill);

        if ($end === 'cancelled') {
            $ledger->cancelBill($bill->fresh(), 'Order was cancelled before delivery.');

            continue;
        }

        if ($receive) {
            $grnLines = [];
            foreach ($items as $i) {
                if ($i[4]) {
                    $grnLines[] = ['inventory_item_id' => $stock[$i[4]]->id, 'quantity' => $i[1], 'unit_cost_cents' => $cents($i[3])];
                }
            }
            if ($grnLines) {
                $grns->receive($supplier->fresh(), [
                    'receipt_date' => $day(max(0, $ago - 1)), 'delivery_note_no' => 'DN-'.substr($no, -4).'-'.rand(10, 99),
                    'supplier_bill_id' => $bill->id, 'notes' => 'Counted and checked by the storekeeper on delivery.',
                ], $grnLines);
            }
        }

        foreach ($pays as [$payAgo, $pct, $method, $ref, $efd]) {
            $bill = $bill->fresh();
            $amount = $pct >= 100 ? $bill->total_cents : (int) (round($bill->total_cents * $pct / 100 / 100) * 100);
            $ledger->createPayment($supplier->fresh(), [
                'amount_cents' => $amount, 'wht_cents' => SupplierTax::suggestWht($supplier, $amount),
                'method' => $method, 'reference' => $ref, 'efd_number' => $efd ?: null,
                'payment_date' => $day($payAgo), 'notes' => null,
            ], [['supplier_bill_id' => $bill->id, 'amount_cents' => min($amount, $bill->balanceCents())]]);
        }
    }

    // documents (with a small placeholder file each)
    foreach ($s['docs'] as [$type, $title, $refNo, $issuedAgo, $expiresIn]) {
        $issue = now()->addDays($issuedAgo)->toDateString();
        $expiry = $expiresIn === null ? null : now()->addDays($expiresIn)->toDateString();
        SupplierDocument::create($sid([
            'supplier_id' => $supplier->id, 'type' => $type, 'title' => $title, 'reference_number' => $refNo,
            'issue_date' => $issue, 'expiry_date' => $expiry,
            'file_path' => $placeholderPdf('supplier-documents', 'demo-'.$supplier->code.'-'.$type, $title, [
                'Issued to: '.$supplier->name, 'Reference: '.$refNo, 'Issued: '.$issue, 'Valid until: '.($expiry ?? 'no expiry'),
            ]),
            'notes' => $expiry && $expiresIn < 0 ? 'Expired — renewed copy requested from the supplier.' : null,
        ]));
    }

    // purchases made over the counter and paid at once
    foreach ($s['cash_expenses'] ?? [] as [$ago, $desc, $cat, $tzs, $ref]) {
        Expense::create(Tenant::stripSchoolId([
            'school_id' => $school->id, 'category_id' => $expCat[$cat]->id, 'amount_cents' => $cents($tzs),
            'description' => $desc, 'vendor' => $supplier->name, 'supplier_id' => $supplier->id, 'receipt_reference' => $ref,
            'expense_date' => $day($ago), 'status' => 'approved', 'approved_at' => now(), 'payment_mode' => 'paid',
            'recorded_by' => Tenant::actorId(), 'approved_by' => Tenant::actorId(),
        ]));
    }

    // a payment that is waiting for the owner (above the approval limit)
    if (($s['pending_payment'] ?? false)) {
        $pendingPayments[] = $supplier;
    }

    $made++;
}

// ── a payment awaiting the owner, and final statuses ─────────────────────────
SupplierSettings::save(['payment_approval_limit_cents' => $originalLimit]);

// The waiting payment is recorded by the accountant, so it needs the owner's approval.
if ($accountant) {
    auth()->setUser($accountant);
}
$imara = Supplier::where('name', 'Imara Builders & Contractors')->first();
if ($imara && ! $imara->payments()->where('status', 'pending_approval')->exists() && ! in_array($imara->name, $skipped, true)) {
    $open = SupplierBill::where('supplier_id', $imara->id)->whereIn('status', SupplierBill::OPEN)->orderBy('bill_date')->first();
    if ($open) {
        $amount = $open->balanceCents();
        $ledger->createPayment($imara, [
            'amount_cents' => $amount, 'wht_cents' => SupplierTax::suggestWht($imara, $amount), 'method' => 'bank',
            'reference' => 'CRDB-TRF-122440', 'efd_number' => 'EFD-0046012', 'payment_date' => $day(1),
            'notes' => 'Balance of phase 2 roofing — recorded by the accountant, awaiting the owner.',
        ], [['supplier_bill_id' => $open->id, 'amount_cents' => $amount]]);
    }
}

foreach (['on_hold', 'inactive'] as $st) {
    foreach ($suppliers as $s) {
        if (($s['status'] ?? null) === $st) {
            Supplier::where('name', $s['name'])->update(['status' => $st, 'deactivated_at' => $st === 'inactive' ? now()->subDays(60) : null]);
        }
    }
}

// Notices: only for what is genuinely waiting, plus document expiry.
SchoolNotification::whereIn('type', ['supplier_bill_pending', 'supplier_payment_pending'])->delete();
foreach (SupplierBill::where('status', 'pending_approval')->with('supplier')->get() as $b) {
    SupplierNotifier::approvalNeeded('supplier_bill_pending', __('suppliers.notify.bill_pending'),
        __('suppliers.notify.bill_pending_body', ['supplier' => $b->supplier->name, 'number' => $b->bill_number, 'amount' => number_format($b->total_cents / 100)]),
        ['bill_id' => $b->id, 'supplier_id' => $b->supplier_id]);
}
foreach (SupplierPayment::where('status', 'pending_approval')->with('supplier')->get() as $p) {
    SupplierNotifier::approvalNeeded('supplier_payment_pending', __('suppliers.notify.payment_pending'),
        __('suppliers.notify.payment_pending_body', ['supplier' => $p->supplier->name, 'amount' => number_format($p->amount_cents / 100)]),
        ['payment_id' => $p->id, 'supplier_id' => $p->supplier_id]);
}
$alerts = SupplierNotifier::sendDueDocumentAlerts();

foreach (Supplier::all() as $sup) {
    $ledger->recompute($sup);
}

echo "school: {$school->name}\ncreated: {$made}\nskipped (already there): ".count($skipped)."\nexpiry notices: {$alerts}\n";
echo 'suppliers '.Supplier::count().', bills '.SupplierBill::count().', payments '.SupplierPayment::count()
    .', receipts '.GoodsReceipt::count().', documents '.SupplierDocument::count()."\n";
echo 'owed '.number_format(Supplier::where('balance_cents', '>', 0)->sum('balance_cents') / 100)." TZS\n";
