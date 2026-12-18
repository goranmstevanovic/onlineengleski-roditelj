<?php
include_once "config/database.php";
include_once "config/core.php";
include_once "config/require_login.php";

$db = (new Database())->getConnection();

$id = (int)($_GET['id'] ?? 0);
$djak_id = (int)($_GET['djak_id'] ?? 0);

// samo dete povezano sa ulogovanim roditeljem (ista provera kao config/resolve_djak.php)
$stmt = $db->prepare("
    SELECT 1 FROM roditelji_djaci rd
    JOIN djaci dj ON dj.id = rd.fk_djak
    WHERE rd.fk_roditelj = :roditelj AND rd.fk_djak = :djak AND rd.active = 1 AND dj.status = 1
    LIMIT 1
");
$stmt->execute([':roditelj' => $_SESSION['user_id'], ':djak' => $djak_id]);
if ($_SESSION['role'] !== 'roditelj' || !$stmt->fetchColumn()) {
    http_response_code(403);
    echo 'Nema podataka';
    exit;
}

$query = "
SELECT 
    k.start,
    k.end,
    g.alias,
    e.prisutan,
    e.opravdao_otsustvo,
    e.komentar,
    k.komentar AS komentar_cas

FROM kalendar k

JOIN grupe g ON g.id = k.fk_grupa

LEFT JOIN evidencija e 
    ON e.termin_id = k.id 
    AND e.djak_id = :djak_id

WHERE k.id = :id
  -- samo casovi grupa u kojima je polaznik aktivan (isto kao spisak casova)
  AND EXISTS (SELECT 1 FROM povezivanje p WHERE p.fk_grupa = k.fk_grupa AND p.fk_djak = :djak_id AND p.status = 1)
LIMIT 1
";

$stmt = $db->prepare($query);
$stmt->bindParam(":id", $id);
$stmt->bindParam(":djak_id", $djak_id);
$stmt->execute();

$d = $stmt->fetch(PDO::FETCH_ASSOC);

if(!$d){
    echo "Nema podataka";
    exit;
}
?>

<div>
    <strong>Grupa:</strong> <?= htmlspecialchars($d['alias']) ?><br><br>

    <strong>Vreme:</strong><br>
    <?= date('d.m.Y H:i', strtotime($d['start'])) ?> - 
    <?= date('H:i', strtotime($d['end'])) ?><br><br>

    <strong>Prisustvo:</strong><br>

    <?php if($d['prisutan'] === null){ ?>
        Nema evidencije
    <?php } elseif($d['prisutan'] == 1){ ?>
        ✔ Prisutan
    <?php } else { ?>
        <?= $d['opravdao_otsustvo'] ? "🟡 Opravdano" : "❌ Neopravdano" ?>
    <?php } ?>
    <br>
   

    <?php if(!empty($d['komentar'])){ ?>
        <strong>Komentar:</strong><br>
        <?= nl2br(htmlspecialchars($d['komentar'])) ?>
    <?php } ?>
       <?php if(!empty($d['komentar_cas'])){ ?>
        <br><strong>Komentar cas:</strong><br>
        <?= nl2br(htmlspecialchars($d['komentar_cas'])) ?>
    <?php } ?>
</div>