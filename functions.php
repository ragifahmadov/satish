<?php
// Hər bölmənin sütun adları və tipi (id və createdAt avtomatik idarə olunur)
$SCHEMA = [
    'salespeople' => [
        ['kod', 'string'], ['soyad', 'string'], ['ad', 'string'], ['ataAdi', 'string'],
        ['vesiqeSeriya', 'string'], ['vesiqeNomre', 'string'], ['finKod', 'string'],
        ['qeydiyyatUnvani', 'string'], ['faktikiUnvan', 'string'],
        ['elaqeNomre1', 'string'], ['elaqeNomre2', 'string'], ['qeyd', 'text'],
        ['iseQebulTarixi', 'date'], ['isdenCixmaTarixi', 'date'],   // QAYDALAR 55
    ],
    'collectors' => [
        ['kod', 'string'], ['soyad', 'string'], ['ad', 'string'], ['ataAdi', 'string'],
        ['vesiqeSeriya', 'string'], ['vesiqeNomre', 'string'], ['finKod', 'string'],
        ['qeydiyyatUnvani', 'string'], ['faktikiUnvan', 'string'],
        ['elaqeNomre1', 'string'], ['elaqeNomre2', 'string'], ['qeyd', 'text'],
        ['iseQebulTarixi', 'date'], ['isdenCixmaTarixi', 'date'],   // QAYDALAR 55
    ],
    'curators' => [
        ['kod', 'string'], ['soyad', 'string'], ['ad', 'string'], ['ataAdi', 'string'],
        ['vesiqeSeriya', 'string'], ['vesiqeNomre', 'string'], ['finKod', 'string'],
        ['qeydiyyatUnvani', 'string'], ['faktikiUnvan', 'string'],
        ['elaqeNomre1', 'string'], ['elaqeNomre2', 'string'], ['qeyd', 'text'],
        ['iseQebulTarixi', 'date'], ['isdenCixmaTarixi', 'date'],   // QAYDALAR 55
    ],
    'customers' => [
        ['kod', 'string'], ['soyad', 'string'], ['ad', 'string'], ['ataAdi', 'string'], ['dogumTarixi', 'date'],
        ['cinsiyet', 'string'], ['vesiqeSeriya', 'string'], ['vesiqeNomre', 'string'], ['finKod', 'string'],
        ['qeydiyyatUnvani', 'string'], ['faktikiUnvan', 'string'],
        ['elaqeNomre1', 'string'], ['elaqeNomre2', 'string'], ['qeyd', 'text'],
    ],
    'contracts' => [
        ['nomre', 'string'], ['tarix', 'date'], ['customerId', 'string'], ['salespersonId', 'string'],
        ['meblag', 'number'], ['ilkinOdenis', 'number'], ['muddet', 'int'], ['qeyd', 'text'], ['tehsilatciTeyinatlari', 'json'],
        ['kuratorTeyinatlari', 'json'], ['mehkemeQeydleri', 'json'],
        // Status (köməkçi məlumat "Müqavilə statusları"nın dəyəri) və onun son dəyişmə tarixi (server yazır) — lookups.php
        ['statusId', 'string'], ['statusTarix', 'date'],
    ],
    // Köməkçi məlumatlar: tip (kod — yalnız sistem tipində, proqram onu kodla tanıyır) və onun dəyərləri
    'lookup_types' => [
        ['kod', 'string'], ['ad', 'string'], ['qeyd', 'text'], ['sistem', 'int'],
    ],
    // Şirkətin borcları (şirkətin özü borcludur): borc kartı və əməliyyatları — company-debts.php
    'company_debts' => [
        ['ad', 'string'], ['tip', 'string'], ['meblag', 'number'], ['baslama', 'date'], ['ayliq', 'number'], ['odenisGunu', 'int'],
        ['qeyd', 'text'], ['veziyyet', 'string'],
    ],
    'company_debt_ops' => [
        ['debtId', 'string'], ['tarix', 'date'], ['meblag', 'number'], ['nov', 'string'], ['qeyd', 'text'],
    ],
    'lookup_values' => [
        ['typeId', 'string'], ['kod', 'string'], ['ad', 'string'], ['sira', 'int'], ['reng', 'string'],
        ['defolt', 'int'], ['aktiv', 'int'], ['sistem', 'int'], ['qeyd', 'text'],
    ],
    // Təhsilatçının gündəlik hesabatı (əl ilə daxil edilir): bir təhsilatçı + bir gün = bir qeyd;
    // gonderilenMebleg = tehsilatMeblegi − benzinXerci − digerXerc (server hesablayır, mənfi ola bilməz)
    'collector_reports' => [
        ['tarix', 'date'], ['collectorId', 'string'], ['tehsilatMeblegi', 'number'], ['benzinXerci', 'number'],
        ['digerXerc', 'number'], ['senedSayi', 'int'], ['gonderilenMebleg', 'number'], ['qeyd', 'text'],
    ],
    // Zənglər (calls.php): müqavilə üzrə müştəriyə zəng; zengVaxti/userId/userName/sn* — server yazır
    'contract_calls' => [
        ['contractId', 'string'], ['zengVaxti', 'string'], ['userId', 'string'], ['userName', 'string'],
        ['kime', 'string'], ['nomre', 'string'], ['elaqeNeticeId', 'string'], ['danisiqNeticeId', 'string'],
        ['vedMeblag', 'number'], ['vedTarix', 'date'], ['novbetiZeng', 'date'], ['qeyd', 'text'],
        ['snQaliq', 'number'], ['snQrafik', 'number'], ['snGecikme', 'int'], ['snStatusId', 'string'],
    ],
    // ANBAR (QAYDALAR 65, anbar.php): mal kartı, anbar (əsas / satıcı), təchizatçı. imeiVar — müqavilədə IMEI/seriya xanası (məcburi deyil)
    'goods' => [
        ['kod', 'string'], ['ad', 'string'], ['kateqoriyaId', 'string'], ['vahid', 'string'], ['satisQiymeti', 'number'],
        ['barkod', 'string'], ['imeiVar', 'int'], ['xidmet', 'int'], ['aktiv', 'int'], ['qeyd', 'text'],
    ],
    'warehouses' => [
        ['kod', 'string'], ['ad', 'string'], ['nov', 'string'], ['salespersonId', 'string'], ['unvan', 'string'],
        ['mesulSexs', 'string'], ['aktiv', 'int'], ['qeyd', 'text'],
    ],
    'suppliers' => [
        ['kod', 'string'], ['ad', 'string'], ['voen', 'string'], ['telefon', 'string'], ['unvan', 'string'],
        ['aktiv', 'int'], ['qeyd', 'text'],
    ],
    // ANBAR — sənədlər və hərəkət reyestri (QAYDALAR 66, stock.php). Yalnız stock-api.php yazır (api.php bu cədvəllər üçün bağlıdır)
    'stock_docs' => [
        ['nov', 'string'], ['nomre', 'string'], ['tarix', 'date'], ['warehouseId', 'string'], ['fromWarehouseId', 'string'],
        ['supplierId', 'string'], ['supplierDocNo', 'string'], ['status', 'string'], ['postedAt', 'string'], ['postedBy', 'string'],
        ['cemSay', 'qty'], ['cemMebleg', 'number'], ['qeyd', 'text'], ['createdBy', 'string'],
    ],
    'stock_doc_lines' => [
        ['docId', 'string'], ['sira', 'int'], ['goodsId', 'string'], ['say', 'qty'], ['qiymet', 'number'], ['mebleg', 'number'], ['maya', 'number'],
    ],
    'stock_moves' => [
        ['tarix', 'date'], ['warehouseId', 'string'], ['goodsId', 'string'], ['say', 'qty'], ['maya', 'number'],
        ['docId', 'string'], ['lineId', 'string'], ['kind', 'string'], ['seq', 'int'],
    ],
    'payments' => [
        ['contractId', 'string'], ['meblag', 'number'], ['odemeTarixi', 'date'], ['collectorId', 'string'],
        ['qeyd', 'text'], ['qrafikAyIndex', 'int'], ['qrafikAyLabel', 'string'], ['emeliyyatNovu', 'string'],
    ],
];

// Abstrakt tip -> konkret MySQL sütun tipi. db.php burdan istifadə edərək
// cədvəlləri yaradır VƏ mövcud cədvəlləri $SCHEMA-ya uyğunlaşdırır (ADD/DROP COLUMN).
$SQL_TYPES = [
    'string' => 'VARCHAR(191)',
    'text'   => 'TEXT',
    'json'   => 'JSON',
    'date'   => 'DATE NULL',
    'number' => 'DECIMAL(12,2)',
    'int'    => 'INT',
    'qty'    => 'DECIMAL(14,3)',   // anbar: say (kəsrli ola bilər)
];

function fail($code, $msg) {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function cast_in($value, $type) {
    switch ($type) {
        case 'json':   return json_encode($value === null ? [] : $value, JSON_UNESCAPED_UNICODE);
        case 'date':   return ($value === '' || $value === null) ? null : $value;
        case 'number': return ($value === '' || $value === null) ? null : (float) $value;
        case 'qty':    return ($value === '' || $value === null) ? null : (float) $value;
        case 'int':    return ($value === '' || $value === null) ? null : (int) $value;
        default:       return $value === null ? '' : $value;
    }
}

function cast_out($value, $type) {
    switch ($type) {
        case 'json':   return $value === null ? [] : json_decode($value, true);
        case 'number': return $value === null ? 0 : (float) $value;
        case 'qty':    return $value === null ? 0 : (float) $value;
        case 'int':    return $value === null ? 0 : (int) $value;
        default:       return $value === null ? '' : $value;
    }
}

function row_out($row, $schema) {
    $out = ['id' => $row['id'], 'createdAt' => $row['createdAt']];
    foreach ($schema as [$name, $type]) {
        $out[$name] = cast_out($row[$name], $type);
    }
    return $out;
}

function make_uuid() {
    $d = random_bytes(16);
    $d[6] = chr(ord($d[6]) & 0x0f | 0x40);
    $d[8] = chr(ord($d[8]) & 0x3f | 0x80);
    $hex = bin2hex($d);
    return substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20,12);
}

