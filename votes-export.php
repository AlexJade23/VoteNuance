<?php
/**
 * Export votes/resultats au format Excel (.xlsx) avec FORMULES via PhpSpreadsheet
 * Genere un fichier multi-onglets pedagogique, relisible par votes-import.php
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

// Recuperer les donnees
$questions = getQuestionsByScrutin($scrutin['id']);
$results = getResultsByScrutin($scrutin['id']);
$emargements = getEmargementsByScrutin($scrutin['id']);
$nbParticipants = count($emargements);

// Mentions selon l'echelle du scrutin
$nbMentions = $scrutin['nb_mentions'] ?? 7;
$mentionsList = getMentionsForScale($nbMentions);
$mentionCodes = array_column($mentionsList, 'code');

// Couleurs des cellules par code de mention (identiques a l'ancien export)
$mentionFill = [
    'AP' => ['1E7B1E', true],  'FP' => ['7BC87B', false], 'PP' => ['CCE5CC', false],
    'SA' => ['F0F0F0', false],
    'PC' => ['F5CCCC', false], 'FC' => ['E68A8A', false], 'AC' => ['C0392B', true],
    'P'  => ['388E3C', true],  'C'  => ['D32F2F', true],
];
$mentionStyle = function ($mc) use ($mentionFill) {
    [$rgb, $whiteText] = $mentionFill[$mc] ?? ['FFFFFF', false];
    $style = ['fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => $rgb]]];
    if ($whiteText) {
        $style['font'] = ['color' => ['rgb' => 'FFFFFF']];
    }
    return $style;
};
$styleFormula = [
    'font' => ['bold' => true],
    'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => 'E8F5E9']],
];

$spreadsheet = new Spreadsheet();

// --- Onglet Resume -----------------------------------------------------------
$sheet = $spreadsheet->getActiveSheet();
$sheet->setTitle('Resume');
xlsxWidths($sheet, [200, 300]);
xlsxHeader($sheet, ['Information', 'Valeur']);

$infos = [
    ['Titre du scrutin', $scrutin['titre']],
    ['Code', $scrutin['code']],
    ['Date debut', $scrutin['debut_at'] ? date('d/m/Y H:i', strtotime($scrutin['debut_at'])) : '-'],
    ['Date fin', $scrutin['fin_at'] ? date('d/m/Y H:i', strtotime($scrutin['fin_at'])) : '-'],
    ['Nombre de participants', $nbParticipants],
    ['Date d\'export', date('d/m/Y H:i')],
];
$row = 2;
foreach ($infos as [$label, $value]) {
    xlsxText($sheet, 1, $row, $label);
    xlsxStyle($sheet, 1, $row, XLSX_STYLE_BOLD);
    if (is_int($value)) {
        xlsxNumber($sheet, 2, $row, $value);
    } else {
        xlsxText($sheet, 2, $row, $value);
    }
    $row++;
}

// --- Onglet Votes bruts (Vote Nuance) ---------------------------------------
// Colonne A = question, puis une colonne par mention, puis Total
$sheet = $spreadsheet->createSheet();
$sheet->setTitle('Votes bruts');
xlsxWidths($sheet, array_merge([300], array_fill(0, count($mentionCodes), 50), [80]));

xlsxText($sheet, 1, 1, 'Question');
xlsxStyle($sheet, 1, 1, XLSX_STYLE_HEADER);
$colMap = [];
foreach ($mentionCodes as $i => $mc) {
    $colMap[$mc] = xlsxCol($i + 2);
    xlsxText($sheet, $i + 2, 1, $mc);
    xlsxStyle($sheet, $i + 2, 1, $mentionStyle($mc));
}
$totalColIdx = count($mentionCodes) + 2;
$totalCol = xlsxCol($totalColIdx);
$firstMentionCol = 'B';
$lastMentionCol = xlsxCol($totalColIdx - 1);
xlsxText($sheet, $totalColIdx, 1, 'Total');
xlsxStyle($sheet, $totalColIdx, 1, XLSX_STYLE_HEADER);

$rowNum = 1;
$voteNuanceQuestions = [];
foreach ($questions as $q) {
    if ($q['type_question'] != 0) { // Vote Nuance uniquement
        continue;
    }
    $rowNum++;
    $voteNuanceQuestions[] = ['question' => $q, 'row' => $rowNum];
    $r = $results[$q['id']] ?? [];

    xlsxText($sheet, 1, $rowNum, $q['titre']);
    foreach ($mentionCodes as $i => $mc) {
        xlsxNumber($sheet, $i + 2, $rowNum, intval($r[strtolower($mc)] ?? 0));
        xlsxStyle($sheet, $i + 2, $rowNum, $mentionStyle($mc));
    }
    xlsxFormula($sheet, $totalColIdx, $rowNum, "=SUM({$firstMentionCol}{$rowNum}:{$lastMentionCol}{$rowNum})");
}

// --- Onglet Calculs Vote Nuance (formules) ----------------------------------
switch ($nbMentions) {
    case 3:
        $dep1Header = 'P-C';
        $dep2Header = '';
        $dep3Header = '';
        $scoreLabel = 'P+SA/2';
        break;
    case 5:
        $dep1Header = 'FP-FC';
        $dep2Header = 'P-C';
        $dep3Header = '';
        $scoreLabel = 'FP+P+SA/2';
        break;
    case 7:
    default:
        $dep1Header = 'AP-AC';
        $dep2Header = 'FP-FC';
        $dep3Header = 'PP-PC';
        $scoreLabel = 'AP+FP+PP+SA/2';
        break;
}
$saCol = $colMap['SA'] ?? 'E';

$sheet = $spreadsheet->createSheet();
$sheet->setTitle('Calculs Vote Nuance');
xlsxWidths($sheet, [300, 100, 80, 80, 80, 100]);
xlsxHeader($sheet, ['Question', 'Score', $dep1Header, $dep2Header, $dep3Header, 'Taux Net %']);

$legend = ['FORMULES UTILISEES :', $scoreLabel, $dep1Header, $dep2Header, $dep3Header, '(Pour-Contre)/Total'];
foreach ($legend as $i => $txt) {
    xlsxText($sheet, $i + 1, 2, $txt);
}
xlsxStyle($sheet, 1, 2, XLSX_STYLE_BOLD);

$calcRowNum = 2;
foreach ($voteNuanceQuestions as $data) {
    $calcRowNum++;
    $s = $data['row'];
    $vb = function ($mc) use ($colMap, $s) {
        return "'Votes bruts'!" . $colMap[$mc] . $s;
    };
    $total = "'Votes bruts'!{$totalCol}{$s}";
    $sa = "'Votes bruts'!{$saCol}{$s}";

    if ($nbMentions == 3) {
        $scoreF = "={$vb('P')}+({$sa}/2)";
        $dep1F = "={$vb('P')}-{$vb('C')}";
        $dep2F = "=0";
        $dep3F = "=0";
        $tauxF = "=IF({$total}=0,0,(({$vb('P')}-{$vb('C')})/{$total})*100)";
    } elseif ($nbMentions == 5) {
        $scoreF = "={$vb('FP')}+{$vb('P')}+({$sa}/2)";
        $dep1F = "={$vb('FP')}-{$vb('FC')}";
        $dep2F = "={$vb('P')}-{$vb('C')}";
        $dep3F = "=0";
        $tauxF = "=IF({$total}=0,0,(({$vb('FP')}+{$vb('P')}-{$vb('FC')}-{$vb('C')})/{$total})*100)";
    } else { // 7 mentions
        $scoreF = "={$vb('AP')}+{$vb('FP')}+{$vb('PP')}+({$sa}/2)";
        $dep1F = "={$vb('AP')}-{$vb('AC')}";
        $dep2F = "={$vb('FP')}-{$vb('FC')}";
        $dep3F = "={$vb('PP')}-{$vb('PC')}";
        $tauxF = "=IF({$total}=0,0,(({$vb('AP')}+{$vb('FP')}+{$vb('PP')}-{$vb('AC')}-{$vb('FC')}-{$vb('PC')})/{$total})*100)";
    }

    xlsxText($sheet, 1, $calcRowNum, $data['question']['titre']);
    foreach ([$scoreF, $dep1F, $dep2F, $dep3F, $tauxF] as $i => $f) {
        xlsxFormula($sheet, $i + 2, $calcRowNum, $f);
        xlsxStyle($sheet, $i + 2, $calcRowNum, $styleFormula);
    }
}

// --- Onglet QCM --------------------------------------------------------------
$qcmQuestions = array_filter($questions, function ($q) { return $q['type_question'] == 4; });
if (!empty($qcmQuestions)) {
    $sheet = $spreadsheet->createSheet();
    $sheet->setTitle('QCM');
    xlsxWidths($sheet, [250, 200, 80, 80]);
    xlsxHeader($sheet, ['Question', 'Reponse', 'Nb votes', '%']);

    $rowNum = 1;
    foreach ($qcmQuestions as $q) {
        $reponses = getReponsesPossibles($q['id']);
        $votesQcm = getVotesQcm($q['id']);
        $totalVotes = array_sum(array_column($votesQcm, 'nb_votes'));

        foreach ($reponses as $rep) {
            $rowNum++;
            $nbVotes = 0;
            foreach ($votesQcm as $v) {
                if ($v['reponse_id'] == $rep['id']) {
                    $nbVotes = $v['nb_votes'];
                    break;
                }
            }
            xlsxText($sheet, 1, $rowNum, $q['titre']);
            xlsxText($sheet, 2, $rowNum, $rep['libelle']);
            xlsxNumber($sheet, 3, $rowNum, intval($nbVotes));
            xlsxFormula($sheet, 4, $rowNum, "=IF(C{$rowNum}=0,0,(C{$rowNum}/" . max(1, $totalVotes) . ")*100)");
        }
    }
}

// --- Onglet Reponses ouvertes ------------------------------------------------
$openQuestions = array_filter($questions, function ($q) { return $q['type_question'] == 1; });
if (!empty($openQuestions)) {
    $sheet = $spreadsheet->createSheet();
    $sheet->setTitle('Reponses ouvertes');
    xlsxWidths($sheet, [250, 500]);
    xlsxHeader($sheet, ['Question', 'Reponse']);

    $rowNum = 1;
    foreach ($openQuestions as $q) {
        foreach (getReponsesOuvertes($q['id']) as $rep) {
            $rowNum++;
            xlsxText($sheet, 1, $rowNum, $q['titre']);
            xlsxText($sheet, 2, $rowNum, $rep['reponse']);
        }
    }
}

// --- Onglet Prefere du lot ---------------------------------------------------
$prefereQuestions = array_filter($questions, function ($q) { return $q['type_question'] == 3; });
if (!empty($prefereQuestions)) {
    $sheet = $spreadsheet->createSheet();
    $sheet->setTitle('Prefere du lot');
    xlsxWidths($sheet, [100, 250, 80, 80]);
    xlsxHeader($sheet, ['Lot', 'Option', 'Nb votes', '%']);

    $rowNum = 1;
    foreach ($prefereQuestions as $q) {
        $votesPrefere = getVotesPrefere($q['id']);
        $totalVotes = array_sum(array_column($votesPrefere, 'nb_votes'));

        foreach ($votesPrefere as $v) {
            $rowNum++;
            xlsxText($sheet, 1, $rowNum, 'Lot ' . intval($q['lot']));
            xlsxText($sheet, 2, $rowNum, $v['option_titre']);
            xlsxNumber($sheet, 3, $rowNum, intval($v['nb_votes']));
            xlsxFormula($sheet, 4, $rowNum, "=IF(C{$rowNum}=0,0,(C{$rowNum}/" . max(1, $totalVotes) . ")*100)");
        }
    }
}

xlsxSend($spreadsheet, 'resultats_' . $scrutin['code'] . '_' . date('Y-m-d'));
