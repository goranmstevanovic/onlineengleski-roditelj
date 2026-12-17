<?php
/** Najava zakazanih OKR testova na pocetnoj (isti fajl kod polaznika i kod roditelja). Ocekuje $db, $moj_id i $okr_dq. */
if (!isset($okr_dq)) {
    http_response_code(404);
    exit;
}
foreach ((new okr_portal($db, (int) $moj_id))->najava() as $okr_t) { ?>
	<div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3 mb-0">
		<span><i class="bx bx-target-lock"></i> <strong>Zakazan OKR test: <?= date('d.m.Y. H:i', strtotime($okr_t['start'])) ?></strong> · <?= okr_portal::e($okr_t['profesor']) ?> · <?= okr_portal::e($okr_t['grupa']) ?></span>
		<a class="btn btn-primary btn-sm" href="okr<?= $okr_dq !== '' ? '?' . str_replace('&amp;', '', $okr_dq) : '' ?>">Pogledaj ciljeve</a>
	</div>
<?php }
