<?php
// PDF: ?djak_id=X&test=ID odrzan test, ?djak_id=X&ciljevi=ID tekuci ciljevi - samo svog deteta
include_once "config/core.php";
include_once "login_checker.php";
include_once "config/database.php";
include_once "config/autoload.php";
include_once "config/resolve_djak.php";
$pdf = (new okr_portal((new Database())->getConnection(), $moj_id))->pdf((int) ($_GET['test'] ?? 0), (int) ($_GET['ciljevi'] ?? 0));
if (!$pdf) {
    http_response_code(404);
    exit('Dokument ne postoji.');
}
while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="OKR.pdf"; filename*=UTF-8\'\'' . rawurlencode($pdf[0]));
header('Content-Length: ' . strlen($pdf[1]));
echo $pdf[1];
