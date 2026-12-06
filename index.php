<?php
require_once __DIR__ . '/auth.php';
require_login(false);
// Təhsilatçıya bağlı istifadəçi yalnız mobil təhsilat səhifəsini işlədir
$u = current_user();
if (!empty($u['collectorId'])) { header('Location: tehsilat.php'); exit; }
// Satıcıya bağlı istifadəçi yalnız mobil satış səhifəsini işlədir (həm təhsilatçıya bağlıdırsa — yuxarıda tehsilat.php, oradan «Satış» keçidi)
if (!empty($u['salespersonId'])) { header('Location: satis.php'); exit; }
readfile(__DIR__ . '/app.html');
