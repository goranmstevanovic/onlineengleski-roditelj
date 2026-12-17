<?php
// OKR: ciljevi kursa i testovi deteta (?djak_id=, proverava resolve_djak.php)
include_once "config/core.php";
include_once "login_checker.php";
include_once "config/database.php";
include_once "config/autoload.php";
include_once "config/resolve_djak.php";
$db = (new Database())->getConnection();
$okr_grupe = (new okr_portal($db, $moj_id))->grupe();
$okr_dq = 'djak_id=' . $moj_id . '&amp;';
$okr_ucionica = false;
ob_start();
include __DIR__ . '/app/okr_sadrzaj.php';
$okr_sadrzaj = ob_get_clean();
?>
<!doctype html>
<html lang="sr">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<link rel="icon" href="images/kalen.png" type="image/png"/>
	<link href="assets/plugins/simplebar/css/simplebar.css" rel="stylesheet" />
	<link href="assets/plugins/perfect-scrollbar/css/perfect-scrollbar.css" rel="stylesheet" />
	<link href="assets/plugins/metismenu/css/metisMenu.min.css" rel="stylesheet"/>
	<link href="assets/css/pace.min.css" rel="stylesheet"/>
	<script src="assets/js/pace.min.js"></script>
	<link href="assets/css/bootstrap.min.css" rel="stylesheet">
	<link href="assets/css/bootstrap-extended.css" rel="stylesheet">
	<link href="https://fonts.googleapis.com/css2?family=Roboto:wght@400;500&display=swap" rel="stylesheet">
	<link href="assets/css/app.css" rel="stylesheet">
	<link href="assets/css/icons.css" rel="stylesheet">
	<link rel="stylesheet" href="assets/css/dark-theme.css"/>
	<link rel="stylesheet" href="assets/css/semi-dark.css"/>
	<link rel="stylesheet" href="assets/css/header-colors.css"/>
	<title>OKR</title>
</head>
<body>
	<div class="wrapper">
		<?php include_once $site . '/app/sidebar.php'; ?>
		<header><?php include __DIR__ . '/app/header.php'; ?></header>
		<div class="page-wrapper"><div class="page-content"><?= $okr_sadrzaj ?></div></div>
		<div class="overlay toggle-icon"></div>
		<a href="javaScript:;" class="back-to-top"><i class='bx bxs-up-arrow-alt'></i></a>
		<footer class="page-footer"><?php include __DIR__ . '/app/footer.php'; ?></footer>
	</div>
	<script src="assets/js/bootstrap.bundle.min.js"></script>
	<script src="assets/js/jquery.min.js"></script>
	<script src="assets/plugins/simplebar/js/simplebar.min.js"></script>
	<script src="assets/plugins/metismenu/js/metisMenu.min.js"></script>
	<script src="assets/plugins/perfect-scrollbar/js/perfect-scrollbar.js"></script>
	<script src="assets/js/app.js"></script>
</body>
</html>
