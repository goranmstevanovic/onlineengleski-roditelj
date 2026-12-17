<?php
/**
 * Sadrzaj taba OKR (isti fajl kod polaznika i kod roditelja).
 * $okr_grupe = okr_portal::grupe(); $okr_dq = '' ili 'djak_id=X&amp;' za linkove; $okr_ucionica = da li se nudi ulazak u online ucionicu.
 */
if (!isset($okr_grupe)) {
    http_response_code(404);
    exit;
}
$e = ['okr_portal', 'e'];
?>
<style>
	.okr-strana { max-width: 1000px; }
	.okr-red { display: flex; justify-content: space-between; gap: 16px; padding: 8px 0; border-top: 1px solid rgba(128, 128, 128, .25); }
	.okr-tekst { white-space: pre-line; overflow-wrap: anywhere; }
	.okr-strana summary { cursor: pointer; }
</style>
<div class="container-fluid mt-2 okr-strana">
	<h5 class="mb-1">OKR – ciljevi kursa i testovi</h5>
	<p class="text-muted">OKR test je usmeni razgovor sa profesorom: proverava se koji su ključni rezultati ispunjeni.</p>
	<?php if (!$okr_grupe) { ?><div class="alert alert-info">Profesor još nije uneo ciljeve kursa.</div><?php } ?>

	<?php foreach ($okr_grupe as $g) { ?>
		<h6 class="mt-4"><i class="bx bx-group"></i> Grupa: <?= $e($g['grupa']) ?><?= $g['u_toku'] ? '' : ' <span class="badge bg-secondary">ranije</span>' ?></h6>

		<?php foreach ($g['predstojeci'] as $t) { $otkazan = (int) $t['status'] === okr::OTKAZAN; $prosao = $t['kraj'] < date('Y-m-d H:i:s'); ?>
			<div class="card mb-2"><div class="card-body d-flex flex-wrap justify-content-between align-items-center gap-2 py-2">
				<div>
					<strong><?= date('d.m.Y. H:i', strtotime($t['start'])) ?></strong>
					<span class="badge bg-<?= $otkazan ? 'secondary' : ($prosao ? 'warning text-dark' : 'primary') ?>"><?= $otkazan ? 'Otkazan' : ($prosao ? 'Čeka rezultat' : 'Zakazan test') ?></span>
					<div class="text-muted small">Profesor: <?= $e($t['profesor']) ?><?= $t['ucionica'] ? ' · Učionica: ' . $e($t['ucionica']) : '' ?></div>
				</div>
				<?php if ($okr_ucionica && !$otkazan && !$prosao && preg_match('#^https?://#i', trim((string) $t['kaltura_link']))) { ?>
					<a class="btn btn-success btn-sm" href="<?= $e(trim($t['kaltura_link'])) ?>" target="_blank" rel="noopener noreferrer">Uđi u učionicu</a>
				<?php } ?>
			</div></div>
		<?php } ?>

		<?php foreach ($g['setovi'] as $s) { if (!$s['aktivan']) { continue; } ?>
			<div class="card mb-2"><div class="card-body">
				<div class="d-flex justify-content-between align-items-center gap-2 mb-2">
					<h6 class="mb-0">Ciljevi <?= (int) $s['redni_broj'] ?></h6>
					<a class="btn btn-outline-secondary btn-sm" href="okr_pdf?<?= $okr_dq ?>ciljevi=<?= (int) $g['id'] ?>" target="_blank"><i class="bx bx-printer"></i> PDF</a>
				</div>
				<?php foreach ($s['ciljevi'] as $c) { ?>
					<div class="fw-bold okr-tekst mt-2"><?= $e($c['tekst']) ?></div>
					<ul class="mb-2"><?php foreach ($c['rezultati'] as $r) { ?><li class="okr-tekst"><?= $e($r) ?></li><?php } ?></ul>
				<?php } ?>
			</div></div>
		<?php } ?>

		<?php foreach ($g['odrzani'] as $i => $t) { ?>
			<details class="card mb-2" <?= $i === 0 ? 'open' : '' ?>>
				<summary class="card-body py-3">
					<strong>Test <?= date('d.m.Y.', strtotime($t['datum'])) ?></strong>
					<span class="badge bg-success ms-1">Ispunjeno <?= (int) $t['ispunjeno'] ?> od <?= (int) $t['ukupno'] ?></span>
					<span class="text-muted small ms-1">Ciljevi <?= (int) $t['ciljevi_broj'] ?>, test br. <?= (int) $t['redni_broj'] ?> · <?= $e($t['profesor']) ?></span>
				</summary>
				<div class="card-body pt-0">
					<?php $cilj = null; foreach ($t['stavke'] as $s) { if ($cilj !== $s['cilj_broj']) { $cilj = $s['cilj_broj']; ?>
						<div class="fw-bold okr-tekst mt-3 mb-1"><?= $e($s['cilj']) ?></div>
					<?php } ?>
						<div class="okr-red"><span class="okr-tekst"><?= $e($s['kljucni_rezultat']) ?></span><strong class="<?= $s['ispunjeno'] ? 'text-success' : 'text-danger' ?>"><?= $s['ispunjeno'] ? 'YES' : 'NO' ?></strong></div>
					<?php } ?>
					<?php if ((string) $t['komentar'] !== '') { ?><div class="alert alert-light border mt-3 mb-0"><strong>Komentar profesora</strong><div class="okr-tekst"><?= $e($t['komentar']) ?></div></div><?php } ?>
					<a class="btn btn-outline-secondary btn-sm mt-3" href="okr_pdf?<?= $okr_dq ?>test=<?= (int) $t['id'] ?>" target="_blank"><i class="bx bx-printer"></i> PDF</a>
				</div>
			</details>
		<?php } ?>
	<?php } ?>
</div>
