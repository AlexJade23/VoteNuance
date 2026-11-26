<?php
/**
 * Export scrutin au format Excel (.xlsx) via PhpSpreadsheet
 * Genere un fichier multi-onglets (Scrutin, Questions, Reponses QCM)
 * relisible par scrutin-import.php
 */

require_once 'config.php';
require_once 'functions.php';
require_once __DIR__ . '/xlsx-helpers.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;

// Verifier que l'utilisateur est connecte
if (!isLoggedIn()) {
    header('HTTP/1.1 401 Unauthorized');
    exit('Non authentifie');
}

$user = getCurrentUser();

// Recuperer le scrutin
$code = $_GET['code'] ?? '';
if (empty($code)) {
    header('HTTP/1.1 400 Bad Request');
    exit('Code scrutin manquant');
}

$scrutin = getScrutinByCode($code);
if (!$scrutin) {
    header('HTTP/1.1 404 Not Found');
    exit('Scrutin introuvable');
}

// Verifier que l'utilisateur est proprietaire
if ($scrutin['owner_id'] != $user['id']) {
    header('HTTP/1.1 403 Forbidden');
    exit('Acces refuse');
}

// Recuperer les questions et reponses
$questions = getQuestionsByScrutin($scrutin['id']);
$reponsesByQuestion = [];
foreach ($questions as $q) {
    if ($q['type_question'] == 4) { // QCM
        $reponsesByQuestion[$q['id']] = getReponsesPossibles($q['id']);
    }
}

$spreadsheet = new Spreadsheet();

// --- Onglet Scrutin (format cle/valeur) -------------------------------------
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Scrutin');
xlsxWidths($sheet, [150, 400]);
xlsxHeader($sheet, ['Champ', 'Valeur']);

$champs = [
    ['Titre', 'text', $scrutin['titre']],
    ['Code', 'text', $scrutin['code']],
    ['Resume', 'text', $scrutin['resume']],
    ['Notice', 'text', $scrutin['notice']],
    ['Image URL', 'text', $scrutin['image_url']],
    ['Date debut', 'text', $scrutin['debut_at']],
    ['Date fin', 'text', $scrutin['fin_at']],
    ['Nb participants attendus', 'num', intval($scrutin['nb_participants_attendus'])],
    ['Nb gagnants', 'num', intval($scrutin['nb_gagnants'])],
    ['Affiche resultats', 'text', $scrutin['affiche_resultats'] ? 'Oui' : 'Non'],
    ['Est public', 'text', $scrutin['est_public'] ? 'Oui' : 'Non'],
    ['Ordre mentions', 'num', intval($scrutin['ordre_mentions'])],
    ['Format vote', 'num', intval($scrutin['format_vote'] ?? 1)],
    ['Couleurs vote', 'num', intval($scrutin['palette_vote'] ?? 1)],
];
$row = 2;
foreach ($champs as [$label, $type, $value]) {
    xlsxText($sheet, 1, $row, $label);
    xlsxStyle($sheet, 1, $row, XLSX_STYLE_BOLD);
    if ($type === 'num') {
        xlsxNumber($sheet, 2, $row, $value);
    } else {
        xlsxText($sheet, 2, $row, $value);
    }
    $row++;
}

// --- Onglet Questions --------------------------------------------------------
$sheet = $spreadsheet->createSheet();
$sheet->setTitle('Questions');
xlsxWidths($sheet, [50, 250, 300, 100, 50, 50, 80, 200]);
xlsxHeader($sheet, ['Ordre', 'Titre', 'Description', 'Type', 'Lot', 'Obligatoire', 'Type ID', 'Image URL']);

$typeLabels = [
    0 => 'Vote nuance',
    1 => 'Reponse ouverte',
    2 => 'Separateur',
    3 => 'Prefere du lot',
    4 => 'QCM'
];
$row = 2;
foreach ($questions as $q) {
    xlsxNumber($sheet, 1, $row, intval($q['ordre']));
    xlsxText($sheet, 2, $row, $q['titre']);
    xlsxText($sheet, 3, $row, $q['question']);
    xlsxText($sheet, 4, $row, $typeLabels[$q['type_question']] ?? 'Inconnu');
    xlsxNumber($sheet, 5, $row, intval($q['lot']));
    xlsxText($sheet, 6, $row, $q['est_obligatoire'] ? 'Oui' : 'Non');
    xlsxNumber($sheet, 7, $row, intval($q['type_question']));
    xlsxText($sheet, 8, $row, $q['image_url']);
    $row++;
}

// --- Onglet Reponses QCM -----------------------------------------------------
$sheet = $spreadsheet->createSheet();
$sheet->setTitle('Reponses QCM');
xlsxWidths($sheet, [250, 50, 300]);
xlsxHeader($sheet, ['Question (titre)', 'Ordre', 'Reponse']);

$row = 2;
foreach ($questions as $q) {
    if ($q['type_question'] == 4 && isset($reponsesByQuestion[$q['id']])) {
        foreach ($reponsesByQuestion[$q['id']] as $r) {
            xlsxText($sheet, 1, $row, $q['titre']);
            xlsxNumber($sheet, 2, $row, intval($r['ordre']));
            xlsxText($sheet, 3, $row, $r['libelle']);
            $row++;
        }
    }
}

xlsxSend($spreadsheet, 'scrutin_' . $scrutin['code'] . '_' . date('Y-m-d'));
