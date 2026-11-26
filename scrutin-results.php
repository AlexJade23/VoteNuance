<?php
require_once 'config.php';
require_once 'functions.php';

$code = $_GET['code'] ?? '';
if (empty($code)) {
    header('Location: index.php');
    exit;
}

$scrutin = getScrutinByCode($code);
if (!$scrutin) {
    header('HTTP/1.0 404 Not Found');
    echo 'Scrutin introuvable';
    exit;
}

// Vérifier accès aux résultats
$now = time();
$fin = $scrutin['fin_at'] ? strtotime($scrutin['fin_at']) : null;
$isEnded = $fin && $now > $fin;

$user = null;
$isOwner = false;
if (isLoggedIn()) {
    $user = getCurrentUser();
    $isOwner = $user && $user['id'] == $scrutin['owner_id'];
}

// Résultats visibles si : scrutin terminé OU affiche_resultats OU propriétaire
if (!$isEnded && !$scrutin['affiche_resultats'] && !$isOwner) {
    header('Location: /' . urlencode($code) . '/v/');
    exit;
}

$questions = getQuestionsByScrutin($scrutin['id']);

// Récupérer les mentions selon l'échelle du scrutin
$nbMentions = $scrutin['nb_mentions'] ?? 7;
$mentions = getMentionsForScale($nbMentions);

// Inverser l'ordre si demandé
$ordreInverse = $scrutin['ordre_mentions'] ?? 0;

// Récupérer les résultats pour une question
function getResultsForQuestion($scrutinId, $questionId, $typeQuestion, $nbMentions = 7) {
    $pdo = getDbConnection();

    if ($typeQuestion == 0) {
        // Vote nuancé - comptage par mention
        $stmt = $pdo->prepare('
            SELECT vote_mention, COUNT(*) as count
            FROM bulletins
            WHERE scrutin_id = ? AND question_id = ? AND est_test = 0 AND vote_mention IS NOT NULL
            GROUP BY vote_mention
            ORDER BY vote_mention
        ');
        $stmt->execute([$scrutinId, $questionId]);
        $counts = [];
        foreach ($stmt->fetchAll() as $row) {
            $counts[$row['vote_mention']] = (int)$row['count'];
        }

        // Récupérer les mentions pour cette échelle
        $mentionsList = getMentionsForScale($nbMentions);

        // Construire un tableau de votes par code de mention
        $votesByCode = [];
        foreach ($mentionsList as $m) {
            $votesByCode[$m['code']] = $counts[$m['rang']] ?? 0;
        }

        // Calcul du classement et des départages avec les fonctions utilitaires
        $classement = calculateVoteNuanceScore($votesByCode, $nbMentions);
        $tiebreakers = calculateTiebreakers($votesByCode, $nbMentions);

        // Calculer pour/contre/neutre
        $pour = 0;
        $contre = 0;
        $neutre = 0;
        foreach ($mentionsList as $m) {
            $count = $votesByCode[$m['code']] ?? 0;
            if ($m['est_partisan'] > 0) {
                $pour += $count;
            } elseif ($m['est_partisan'] < 0) {
                $contre += $count;
            } else {
                $neutre += $count;
            }
        }

        $total = array_sum($counts);

        // Taux partisans
        $tauxPartisans = $total > 0 ? round(($pour / $total) * 100, 1) : 0;
        $tauxOpposants = $total > 0 ? round(($contre / $total) * 100, 1) : 0;
        $tauxPartisansNet = $total > 0 ? round((($pour - $contre) / $total) * 100, 1) : 0;

        return [
            'type' => 'nuance',
            'counts' => $counts,
            'votesByCode' => $votesByCode,
            'classement' => $classement,
            'niveau1' => $tiebreakers[0],
            'niveau2' => $tiebreakers[1],
            'niveau3' => $tiebreakers[2],
            'pour' => $pour,
            'contre' => $contre,
            'neutre' => $neutre,
            'total' => $total,
            'tauxPartisans' => $tauxPartisans,
            'tauxOpposants' => $tauxOpposants,
            'tauxPartisansNet' => $tauxPartisansNet
        ];
    } elseif ($typeQuestion == 1) {
        // Réponse ouverte - liste des réponses
        $stmt = $pdo->prepare('
            SELECT reponse
            FROM bulletins
            WHERE scrutin_id = ? AND question_id = ? AND est_test = 0 AND reponse IS NOT NULL AND reponse != ""
            ORDER BY vote_at
        ');
        $stmt->execute([$scrutinId, $questionId]);
        return [
            'type' => 'open',
            'responses' => $stmt->fetchAll(PDO::FETCH_COLUMN)
        ];
    } elseif ($typeQuestion == 4) {
        // QCM - comptage par réponse
        $stmt = $pdo->prepare('
            SELECT reponse, COUNT(*) as count
            FROM bulletins
            WHERE scrutin_id = ? AND question_id = ? AND est_test = 0 AND reponse IS NOT NULL
            GROUP BY reponse
            ORDER BY count DESC
        ');
        $stmt->execute([$scrutinId, $questionId]);
        $results = $stmt->fetchAll();
        $total = array_sum(array_column($results, 'count'));
        return [
            'type' => 'qcm',
            'results' => $results,
            'total' => $total
        ];
    } elseif ($typeQuestion == 3) {
        // Prefere du lot - comptage par reponse, trie par votes decroissants
        $stmt = $pdo->prepare('
            SELECT reponse, COUNT(*) as count
            FROM bulletins
            WHERE scrutin_id = ? AND question_id = ? AND est_test = 0 AND reponse IS NOT NULL
            GROUP BY reponse
            ORDER BY count DESC
        ');
        $stmt->execute([$scrutinId, $questionId]);
        $results = $stmt->fetchAll();
        $total = array_sum(array_column($results, 'count'));
        return [
            'type' => 'prefere',
            'results' => $results,
            'total' => $total
        ];
    }

    return null;
}

// Compter les participants
$pdo = getDbConnection();
$stmt = $pdo->prepare('SELECT COUNT(DISTINCT ballot_hash) FROM bulletins WHERE scrutin_id = ? AND est_test = 0');
$stmt->execute([$scrutin['id']]);
$nbParticipants = $stmt->fetchColumn();

// Collecter tous les résultats vote nuancé GROUPÉS PAR LOT
$resultsByLot = [];
foreach ($questions as $question) {
    if ($question['type_question'] == 0) {
        $results = getResultsForQuestion($scrutin['id'], $question['id'], 0, $nbMentions);
        if ($results && $results['total'] > 0) {
            $results['titre'] = $question['titre'];
            $results['id'] = $question['id'];
            $results['ordre'] = $question['ordre'];
            $results['lot'] = intval($question['lot'] ?? 0);

            $lot = $results['lot'];
            if (!isset($resultsByLot[$lot])) {
                $resultsByLot[$lot] = [];
            }
            $resultsByLot[$lot][] = $results;
        }
    }
}

// Trier les lots par numéro
ksort($resultsByLot);

// Fonction pour normaliser les résultats d'un lot
function normalizeResults(&$results, $nbMentions = 7) {
    if (empty($results)) return;

    $maxVotes = max(array_column($results, 'total'));

    foreach ($results as &$r) {
        $delta = $maxVotes - $r['total'];
        if ($delta > 0) {
            // Ajouter delta aux votes "Sans Avis"
            $r['votesByCode']['SA'] = ($r['votesByCode']['SA'] ?? 0) + $delta;
            $r['neutre'] = $r['votesByCode']['SA'];
            $r['total'] = $maxVotes;

            // Recalculer le classement avec les fonctions utilitaires
            $r['classement'] = calculateVoteNuanceScore($r['votesByCode'], $nbMentions);
            $tiebreakers = calculateTiebreakers($r['votesByCode'], $nbMentions);
            $r['niveau1'] = $tiebreakers[0];
            $r['niveau2'] = $tiebreakers[1];
            $r['niveau3'] = $tiebreakers[2];

            // Mettre à jour counts pour la compatibilité avec les graphiques
            $mentionsList = getMentionsForScale($nbMentions);
            foreach ($mentionsList as $m) {
                $r['counts'][$m['rang']] = $r['votesByCode'][$m['code']] ?? 0;
            }

            $pour = $r['pour'];
            $contre = $r['contre'];
            $r['tauxPartisans'] = $maxVotes > 0 ? round(($pour / $maxVotes) * 100, 1) : 0;
            $r['tauxOpposants'] = $maxVotes > 0 ? round(($contre / $maxVotes) * 100, 1) : 0;
            $r['tauxPartisansNet'] = $maxVotes > 0 ? round((($pour - $contre) / $maxVotes) * 100, 1) : 0;
        }
    }
    unset($r);
}

// Fonction pour trier par classement
function sortByClassement($results) {
    usort($results, function($a, $b) {
        // 1. Trier par classement décroissant
        $cmp = $b['classement'] <=> $a['classement'];
        if ($cmp !== 0) return $cmp;

        // 2. Départage niveau 1 : AP - AC (avis absolus)
        $cmp = $b['niveau1'] <=> $a['niveau1'];
        if ($cmp !== 0) return $cmp;

        // 3. Départage niveau 2 : FP - FC (avis francs)
        $cmp = $b['niveau2'] <=> $a['niveau2'];
        if ($cmp !== 0) return $cmp;

        // 4. Départage niveau 3 : PP - PC (avis normaux)
        return $b['niveau3'] <=> $a['niveau3'];
    });
    return $results;
}

// Fonction pour trier par ordre initial
function sortByOrdre($results) {
    usort($results, function($a, $b) {
        return $a['ordre'] - $b['ordre'];
    });
    return $results;
}

// Fonction pour trouver le classement minimum
function findClassementMini($results) {
    $mini = PHP_FLOAT_MAX;
    foreach ($results as $r) {
        if ($r['classement'] < $mini) {
            $mini = $r['classement'];
        }
    }
    return $mini == PHP_FLOAT_MAX ? 0 : $mini;
}

// Fonction pour calculer les rangs avec ex aequo (1,2,3,3,5,6...)
function calculateRanks($results) {
    $ranks = [];
    $prevResult = null;
    $currentRank = 0;

    foreach ($results as $idx => $r) {
        $position = $idx + 1;

        if ($prevResult === null) {
            // Premier élément
            $currentRank = 1;
        } elseif ($r['classement'] == $prevResult['classement']
                  && $r['niveau1'] == $prevResult['niveau1']
                  && $r['niveau2'] == $prevResult['niveau2']
                  && $r['niveau3'] == $prevResult['niveau3']) {
            // Ex aequo : garder le même rang
        } else {
            // Nouveau rang = position actuelle
            $currentRank = $position;
        }

        $ranks[] = $currentRank;
        $prevResult = $r;
    }

    return $ranks;
}

// Préparer les données pour chaque lot
$lotsData = [];
foreach ($resultsByLot as $lotNum => $results) {
    normalizeResults($results, $nbMentions);

    $classement = sortByClassement($results);
    $ordre = sortByOrdre($results);
    $classementMini = findClassementMini($classement);
    $ranks = calculateRanks($classement);

    $lotsData[$lotNum] = [
        'classement' => $classement,
        'ordre' => $ordre,
        'classementMini' => $classementMini,
        'ranks' => $ranks,
        'showOrdre' => ($lotNum == 0) // Afficher l'ordre initial seulement pour lot 0
    ];
}

// Construire les séries pour Chart.js (comme get_datasets en Python)
function buildChartDatasets($results, $classementMini, $mentions) {
    if (empty($results)) return [];

    // Série 1 : barre blanche de décalage
    $decalages = [];
    foreach ($results as $r) {
        $decalages[] = round($r['classement'] - $classementMini, 1);
    }

    $datasets = [
        [
            'label' => ' ',
            'backgroundColor' => 'white',
            'borderColor' => 'white',
            'borderWidth' => 0,
            'data' => $decalages
        ]
    ];

    // Séries 2-8 : mentions dans l'ordre AC -> AP (rang 1 à 7)
    foreach ($mentions as $mention) {
        $rang = (int)$mention['rang'];
        $data = [];
        foreach ($results as $r) {
            $data[] = $r['counts'][$rang] ?? 0;
        }
        $datasets[] = [
            'label' => $mention['libelle'],
            'backgroundColor' => $mention['couleur'],
            'borderColor' => 'white',
            'borderWidth' => 1,
            'data' => $data
        ];
    }

    return $datasets;
}

// Préparer les données JSON pour chaque lot
$lotsChartData = [];
foreach ($lotsData as $lotNum => $data) {
    $labelsClassement = [];
    foreach ($data['classement'] as $idx => $r) {
        $labelsClassement[] = ($idx + 1);
    }

    $labelsOrdre = [];
    foreach ($data['ordre'] as $idx => $r) {
        $labelsOrdre[] = ($idx + 1);
    }

    $lotsChartData[$lotNum] = [
        'labelsClassement' => $labelsClassement,
        'labelsOrdre' => $labelsOrdre,
        'datasetsClassement' => buildChartDatasets($data['classement'], $data['classementMini'], $mentions),
        'datasetsOrdre' => buildChartDatasets($data['ordre'], $data['classementMini'], $mentions),
        'classement' => $data['classement'],
        'ordre' => $data['ordre'],
        'ranks' => $data['ranks'],
        'showOrdre' => $data['showOrdre']
    ];
}

// Recuperer la timeline de participation (pour le proprietaire uniquement)
$participationTimeline = null;
if ($isOwner && $nbParticipants > 0) {
    $participationTimeline = getParticipationTimeline($scrutin['id']);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Resultats - <?php echo htmlspecialchars($scrutin['titre']); ?></title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-adapter-date-fns"></script>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: #f5f5f5;
            min-height: 100vh;
            padding: 20px;
        }
        .container { max-width: 1200px; margin: 0 auto; }
        .header {
            background: white;
            padding: 25px 30px;
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
        .header-top { display: flex; justify-content: space-between; align-items: flex-start; }
        .header h1 { color: #333; font-size: 24px; margin-bottom: 10px; }
        .header-meta { display: flex; gap: 20px; color: #666; font-size: 14px; margin-top: 10px; }
        .status { padding: 6px 14px; border-radius: 20px; font-size: 13px; font-weight: 600; }
        .status-ended { background: #6c757d; color: white; }
        .status-active { background: #28a745; color: white; }
        .card {
            background: white;
            padding: 25px 30px;
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            margin-bottom: 20px;
        }
        .card h2 {
            color: #333;
            font-size: 18px;
            margin-bottom: 20px;
            padding-bottom: 10px;
            border-bottom: 2px solid #667eea;
        }
        .chart-wrapper {
            width: 100%;
            min-height: 400px;
            position: relative;
        }
        .chart-wrapper canvas {
            max-width: 100%;
        }
        .legende {
            display: inline;
            font-size: 12px;
            color: #555;
            margin-right: 5px;
        }
        .questions-list {
            margin-top: 15px;
            padding: 15px;
            background: #f8f9fa;
            border-radius: 8px;
            font-size: 13px;
            line-height: 1.6;
        }
        .result-card { border-left: 4px solid #667eea; }
        .question-header { display: flex; align-items: flex-start; margin-bottom: 20px; }
        .question-number {
            background: #667eea;
            color: white;
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            margin-right: 15px;
            flex-shrink: 0;
        }
        .question-title { font-size: 18px; font-weight: 600; color: #333; }
        .qcm-result { margin-bottom: 12px; }
        .qcm-label { display: flex; justify-content: space-between; margin-bottom: 5px; font-size: 14px; }
        .qcm-bar-container { height: 20px; background: #e9ecef; border-radius: 10px; overflow: hidden; }
        .qcm-bar-fill { height: 100%; background: #667eea; border-radius: 10px; }
        .open-responses { max-height: 300px; overflow-y: auto; }
        .open-response-item {
            padding: 12px 15px;
            background: #f8f9fa;
            border-radius: 6px;
            margin-bottom: 8px;
            font-size: 14px;
            line-height: 1.5;
        }
        .no-responses { color: #666; font-style: italic; text-align: center; padding: 20px; }
        .back-link { display: inline-block; margin-bottom: 20px; color: #667eea; text-decoration: none; }
        .back-link:hover { text-decoration: underline; }

        /* Prefere du lot results */
        .prefere-result {
            display: flex;
            align-items: center;
            gap: 15px;
            margin-bottom: 12px;
            padding: 10px;
            border-radius: 8px;
            background: #f8f9fa;
        }
        .prefere-winner {
            background: #e8f5e9;
            border: 2px solid #28a745;
        }
        .prefere-rank {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            background: #667eea;
            color: white;
            display: flex;
            align-items: center;
            justify-content: center;
            font-weight: bold;
            font-size: 14px;
            flex-shrink: 0;
        }
        .prefere-winner .prefere-rank {
            background: #28a745;
        }
        .prefere-content {
            flex: 1;
        }
        .winner-bar {
            background: #28a745 !important;
        }
        .btn { padding: 10px 20px; border: none; border-radius: 6px; font-size: 14px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
        .btn-primary { background: #667eea; color: white; }
        .btn-secondary { background: #6c757d; color: white; }
        .btn-secondary:hover { background: #5a6268; }
        .participants-count { text-align: center; color: #666; font-size: 14px; margin-bottom: 15px; }
        #mode-portrait { display: none; }
        @media (max-width: 639px) {
            .mode-paysage-chart { display: none !important; }
            #mode-portrait { display: block; }
        }
        /* Graphique participation */
        .participation-chart-wrapper {
            height: 250px;
            position: relative;
        }
        .participation-controls {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 15px;
            flex-wrap: wrap;
            gap: 10px;
        }
        .participation-controls select {
            padding: 8px 12px;
            border: 1px solid #ddd;
            border-radius: 6px;
            font-size: 14px;
            background: white;
            cursor: pointer;
        }
        .participation-info {
            font-size: 13px;
            color: #666;
        }
        .participation-info .granularity {
            background: #e7f3ff;
            padding: 4px 8px;
            border-radius: 4px;
            font-weight: 500;
        }
        <?php echo getTestBannerCSS(); ?>
    </style>
</head>
<body>
<?php echo renderTestBanner(); ?>
    <div class="container">
        <a href="/<?php echo urlencode($code); ?>/v/" class="back-link">&#8592; Retour au scrutin</a>

        <div class="header">
            <div class="header-top">
                <div>
                    <h1>Resultats : <?php echo htmlspecialchars($scrutin['titre']); ?></h1>
                    <div class="header-meta">
                        <span><?php echo $nbParticipants; ?> votant<?php echo $nbParticipants > 1 ? 's' : ''; ?></span>
                        <?php if ($scrutin['fin_at']): ?>
                        <span>Cloture : <?php echo date('d/m/Y H:i', strtotime($scrutin['fin_at'])); ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <span class="status <?php echo $isEnded ? 'status-ended' : 'status-active'; ?>">
                    <?php echo $isEnded ? 'Termine' : 'En cours'; ?>
                </span>
            </div>
        </div>

        <?php if ($isOwner && $participationTimeline && !empty($participationTimeline['data'])): ?>
        <!-- Graphique evolution participation (proprietaire uniquement) -->
        <div class="card">
            <h2>Evolution de la participation</h2>
            <div class="participation-controls">
                <select id="participationMode" onchange="updateParticipationChart()">
                    <option value="cumulative">Cumul</option>
                    <option value="period">Par periode</option>
                </select>
                <div class="participation-info">
                    <span class="granularity">
                        <?php
                        $granLabel = [
                            'minute' => 'Par minute',
                            'hour' => 'Par heure',
                            'day' => 'Par jour'
                        ];
                        echo $granLabel[$participationTimeline['granularity']] ?? 'Auto';
                        ?>
                    </span>
                    - <?php echo $participationTimeline['total']; ?> participant<?php echo $participationTimeline['total'] > 1 ? 's' : ''; ?> au total
                </div>
            </div>
            <div class="participation-chart-wrapper">
                <canvas id="participationChart"></canvas>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($nbParticipants == 0): ?>
        <div class="card">
            <p style="text-align: center; color: #666; padding: 40px;">
                Aucun vote n'a encore ete enregistre.
            </p>
        </div>
        <?php else: ?>

        <?php foreach ($lotsChartData as $lotNum => $lotData): ?>
        <?php if (!empty($lotData['classement'])): ?>

        <?php if ($lotData['showOrdre']): ?>
        <!-- Lot <?php echo $lotNum; ?> : Graphique ordre initial (seulement pour lot 0) -->
        <div class="card mode-paysage-chart">
            <h2><?php echo $lotNum > 0 ? "Lot $lotNum - " : ''; ?>Classement dans l'ordre initial des questions</h2>
            <div class="chart-wrapper">
                <canvas id="chartOrdre_<?php echo $lotNum; ?>"></canvas>
            </div>
            <div class="questions-list">
                <?php foreach ($lotData['ordre'] as $idx => $r): ?>
                <span class="legende"><?php echo ($idx + 1); ?>. <?php echo htmlspecialchars($r['titre']); ?> |</span>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Lot <?php echo $lotNum; ?> : Graphique classement -->
        <div class="card mode-paysage-chart">
            <h2><?php echo $lotNum > 0 ? "Lot $lotNum - " : ''; ?>Classement par taux de partisans net</h2>
            <div class="chart-wrapper">
                <canvas id="chartClassement_<?php echo $lotNum; ?>"></canvas>
            </div>
            <div class="questions-list">
                <?php foreach ($lotData['classement'] as $idx => $r): ?>
                <span class="legende"><?php echo ($idx + 1); ?>. <?php echo htmlspecialchars($r['titre']); ?> |</span>
                <?php endforeach; ?>
            </div>
        </div>

        <?php endif; ?>
        <?php endforeach; ?>

        <div id="mode-portrait" class="card">
            <p style="text-align: center; padding: 20px;">
                Un ecran en mode Paysage d'au moins 640px de large est necessaire pour afficher correctement les resultats.
                Merci de tourner votre ecran ou de regarder sur un ecran d'ordinateur.
            </p>
        </div>

        <?php
        // Autres types de questions (QCM, ouvertes)
        $questionNum = 0;
        foreach ($questions as $question):
            if ($question['type_question'] == 2) continue; // Ignorer separateurs
            if ($question['type_question'] == 0) continue; // Deja affiche dans le graphe
            $questionNum++;
            $results = getResultsForQuestion($scrutin['id'], $question['id'], $question['type_question'], $nbMentions);
            if (!$results) continue;
        ?>

        <div class="card result-card">
            <div class="question-header">
                <span class="question-number"><?php echo $questionNum; ?></span>
                <span class="question-title"><?php echo htmlspecialchars($question['titre']); ?></span>
            </div>

            <?php if ($results['type'] === 'qcm'): ?>
            <?php foreach ($results['results'] as $r):
                $percent = $results['total'] > 0 ? ($r['count'] / $results['total']) * 100 : 0;
            ?>
            <div class="qcm-result">
                <div class="qcm-label">
                    <span><?php echo htmlspecialchars($r['reponse']); ?></span>
                    <span><?php echo $r['count']; ?></span>
                </div>
                <div class="qcm-bar-container">
                    <div class="qcm-bar-fill" style="width: <?php echo $percent; ?>%;"></div>
                </div>
            </div>
            <?php endforeach; ?>

            <?php elseif ($results['type'] === 'prefere'): ?>
            <!-- Prefere du lot : affichage avec classement -->
            <?php foreach ($results['results'] as $idx => $r):
                $percent = $results['total'] > 0 ? ($r['count'] / $results['total']) * 100 : 0;
                $isFirst = ($idx === 0);
            ?>
            <div class="prefere-result <?php echo $isFirst ? 'prefere-winner' : ''; ?>">
                <div class="prefere-rank"><?php echo $idx + 1; ?></div>
                <div class="prefere-content">
                    <div class="qcm-label">
                        <span><?php echo htmlspecialchars($r['reponse']); ?></span>
                        <span><?php echo $r['count']; ?> vote<?php echo $r['count'] > 1 ? 's' : ''; ?> (<?php echo round($percent, 1); ?>%)</span>
                    </div>
                    <div class="qcm-bar-container">
                        <div class="qcm-bar-fill <?php echo $isFirst ? 'winner-bar' : ''; ?>" style="width: <?php echo $percent; ?>%;"></div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>

            <?php elseif ($results['type'] === 'open'): ?>
            <?php if (empty($results['responses'])): ?>
            <div class="no-responses">Aucune reponse</div>
            <?php else: ?>
            <div class="open-responses">
                <?php foreach ($results['responses'] as $response): ?>
                <div class="open-response-item"><?php echo nl2br(htmlspecialchars($response)); ?></div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <?php endif; ?>
        </div>

        <?php endforeach; ?>
        <?php endif; ?>

        <?php if ($isOwner): ?>
        <div class="card" style="text-align: center; display: flex; gap: 15px; justify-content: center; flex-wrap: wrap;">
            <button onclick="exportResultsCsv()" class="btn btn-secondary">Exporter CSV</button>
            <a href="/<?php echo urlencode($code); ?>/pdf/" class="btn btn-secondary" target="_blank">Exporter PDF</a>
            <a href="/votes-export.php?code=<?php echo urlencode($code); ?>" class="btn btn-secondary" title="Excel avec formules">Exporter Excel</a>
            <a href="/votes-import.php?code=<?php echo urlencode($code); ?>" class="btn btn-secondary" title="Importer des votes (fusion offline/online)">Importer Excel</a>
            <a href="/<?php echo urlencode($code); ?>/s/" class="btn btn-primary">Modifier le scrutin</a>
        </div>
        <?php endif; ?>
    </div>

    <script>
    // Donnees pour l'export CSV
    var exportData = {
        scrutin: <?php echo json_encode([
            'titre' => $scrutin['titre'],
            'code' => $scrutin['code'],
            'nbParticipants' => $nbParticipants,
            'dateExport' => date('Y-m-d H:i:s'),
            'nbMentions' => $nbMentions
        ]); ?>,
        lotsData: <?php echo json_encode($lotsChartData); ?>,
        mentions: <?php echo json_encode($mentions); ?>,
        otherResults: <?php
            $otherResults = [];
            foreach ($questions as $q) {
                if ($q['type_question'] == 2 || $q['type_question'] == 0) continue;
                $r = getResultsForQuestion($scrutin['id'], $q['id'], $q['type_question'], $nbMentions);
                if ($r) {
                    $r['titre'] = $q['titre'];
                    $r['lot'] = intval($q['lot'] ?? 0);
                    $otherResults[] = $r;
                }
            }
            echo json_encode($otherResults);
        ?>
    };

    function exportResultsCsv() {
        var csv = '\ufeff'; // BOM UTF-8 pour Excel
        var d = exportData;

        // En-tete
        csv += 'Resultats du scrutin: ' + d.scrutin.titre + '\n';
        csv += 'Code: ' + d.scrutin.code + '\n';
        csv += 'Participants: ' + d.scrutin.nbParticipants + '\n';
        csv += 'Export: ' + d.scrutin.dateExport + '\n';
        csv += '\n';

        // Resultats Vote Nuance par lot
        if (d.lotsData) {
            // Construire l'en-tete dynamique selon les mentions
            var mentionCodes = d.mentions.map(function(m) { return m.code; });
            var headerMentions = mentionCodes.join(',');

            // Colonnes de departage selon l'echelle
            var departageHeader = '';
            if (d.scrutin.nbMentions == 7) {
                departageHeader = 'AP-AC,FP-FC,PP-PC,';
            } else if (d.scrutin.nbMentions == 5) {
                departageHeader = 'FP-FC,P-C,,';
            } else {
                departageHeader = 'P-C,,,';
            }

            Object.keys(d.lotsData).forEach(function(lotNum) {
                var lotData = d.lotsData[lotNum];
                if (lotData.classement && lotData.classement.length > 0) {
                    var lotTitle = lotNum == 0 ? 'RESULTATS VOTE NUANCE' : 'RESULTATS VOTE NUANCE - LOT ' + lotNum;
                    csv += '=== ' + lotTitle + ' ===\n';
                    csv += 'Rang,Question,Classement,' + headerMentions + ',' + departageHeader + 'Total,Taux Partisans Net\n';

                    lotData.classement.forEach(function(r, idx) {
                        var votesByCode = r.votesByCode || {};
                        var rank = lotData.ranks ? lotData.ranks[idx] : (idx + 1);
                        csv += rank + ',';
                        csv += '"' + (r.titre || '').replace(/"/g, '""') + '",';
                        csv += r.classement.toFixed(1) + ',';

                        // Ajouter les votes pour chaque mention
                        d.mentions.forEach(function(m) {
                            csv += (votesByCode[m.code] || 0) + ',';
                        });

                        // Departages
                        csv += (r.niveau1 || 0) + ',';
                        csv += (r.niveau2 || 0) + ',';
                        csv += (r.niveau3 || 0) + ',';
                        csv += r.total + ',';
                        csv += r.tauxPartisansNet + '%\n';
                    });
                    csv += '\n';
                }
            });
        }

        // Autres resultats (QCM, ouvertes)
        if (d.otherResults && d.otherResults.length > 0) {
            d.otherResults.forEach(function(r) {
                if (r.type === 'qcm') {
                    csv += '=== QCM: ' + r.titre + ' ===\n';
                    csv += 'Reponse,Nombre,Pourcentage\n';
                    r.results.forEach(function(item) {
                        var pct = r.total > 0 ? ((item.count / r.total) * 100).toFixed(1) : 0;
                        csv += '"' + (item.reponse || '').replace(/"/g, '""') + '",' + item.count + ',' + pct + '%\n';
                    });
                    csv += '\n';
                } else if (r.type === 'prefere') {
                    csv += '=== Prefere du lot: ' + r.titre + ' ===\n';
                    csv += 'Rang,Option,Votes,Pourcentage\n';
                    r.results.forEach(function(item, idx) {
                        var pct = r.total > 0 ? ((item.count / r.total) * 100).toFixed(1) : 0;
                        csv += (idx + 1) + ',"' + (item.reponse || '').replace(/"/g, '""') + '",' + item.count + ',' + pct + '%\n';
                    });
                    csv += '\n';
                } else if (r.type === 'open') {
                    csv += '=== Question ouverte: ' + r.titre + ' ===\n';
                    csv += 'Reponses\n';
                    r.responses.forEach(function(resp) {
                        csv += '"' + (resp || '').replace(/"/g, '""').replace(/\n/g, ' ') + '"\n';
                    });
                    csv += '\n';
                }
            });
        }

        // Telecharger
        var blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
        var link = document.createElement('a');
        var url = URL.createObjectURL(blob);
        var date = new Date().toISOString().slice(0, 10);
        link.setAttribute('href', url);
        link.setAttribute('download', 'resultats_' + d.scrutin.code + '_' + date + '.csv');
        link.style.visibility = 'hidden';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
    }
    </script>

    <?php if ($isOwner && $participationTimeline && !empty($participationTimeline['data'])): ?>
    <script>
    // Donnees pour le graphique de participation
    const participationData = <?php echo json_encode($participationTimeline); ?>;
    let participationChart = null;

    // Determiner l'unite de temps selon la granularite
    function getTimeUnit() {
        switch (participationData.granularity) {
            case 'minute': return 'minute';
            case 'hour': return 'hour';
            case 'day': return 'day';
            default: return 'hour';
        }
    }

    function createParticipationChart() {
        const ctx = document.getElementById('participationChart');
        if (!ctx) return;

        const mode = document.getElementById('participationMode').value;
        const isCumulative = (mode === 'cumulative');

        const data = isCumulative ? participationData.cumulative : participationData.data;
        const chartType = isCumulative ? 'line' : 'bar';
        const label = isCumulative ? 'Cumul participants' : 'Participants par periode';
        const bgColor = isCumulative ? 'rgba(102, 126, 234, 0.2)' : 'rgba(102, 126, 234, 0.7)';
        const borderColor = 'rgba(102, 126, 234, 1)';

        if (participationChart) {
            participationChart.destroy();
        }

        participationChart = new Chart(ctx.getContext('2d'), {
            type: chartType,
            data: {
                datasets: [{
                    label: label,
                    data: data,
                    backgroundColor: bgColor,
                    borderColor: borderColor,
                    borderWidth: 2,
                    fill: isCumulative,
                    tension: 0.3,
                    pointRadius: isCumulative ? 4 : 0,
                    pointHoverRadius: 6
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            title: function(context) {
                                const date = new Date(context[0].parsed.x);
                                if (participationData.granularity === 'day') {
                                    return date.toLocaleDateString('fr-FR');
                                } else {
                                    return date.toLocaleDateString('fr-FR') + ' ' + date.toLocaleTimeString('fr-FR', {hour: '2-digit', minute: '2-digit'});
                                }
                            },
                            label: function(context) {
                                return context.parsed.y + ' participant' + (context.parsed.y > 1 ? 's' : '');
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        type: 'time',
                        time: {
                            unit: getTimeUnit(),
                            displayFormats: {
                                minute: 'HH:mm',
                                hour: 'dd/MM HH\'h\'',
                                day: 'dd/MM'
                            },
                            tooltipFormat: 'dd/MM/yyyy HH:mm'
                        },
                        grid: { display: false },
                        ticks: {
                            maxRotation: 45,
                            minRotation: 0
                        }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: {
                            stepSize: 1,
                            callback: function(value) {
                                if (Number.isInteger(value)) return value;
                            }
                        }
                    }
                }
            }
        });
    }

    function updateParticipationChart() {
        createParticipationChart();
    }

    // Initialiser le graphique au chargement
    document.addEventListener('DOMContentLoaded', createParticipationChart);
    </script>
    <?php endif; ?>

    <?php if (!empty($lotsChartData)): ?>
    <script>
    // Donnees pour les graphiques par lot
    const lotsChartData = <?php echo json_encode($lotsChartData); ?>;

    // Configuration commune Chart.js
    const chartOptions = {
        animation: { duration: 2000, easing: "easeOutCirc" },
        responsive: true,
        maintainAspectRatio: false,
        indexAxis: 'x',
        scales: {
            x: { stacked: true },
            y: { stacked: true, display: false }
        },
        plugins: {
            legend: { display: false },
            tooltip: {
                callbacks: {
                    label: function(context) {
                        if (context.dataset.label === ' ') return null;
                        return context.dataset.label + ': ' + context.parsed.y;
                    }
                }
            }
        }
    };

    // Créer les graphiques pour chaque lot
    Object.keys(lotsChartData).forEach(function(lotNum) {
        const lotData = lotsChartData[lotNum];

        // Graphique ordre initial (seulement si showOrdre = true)
        if (lotData.showOrdre) {
            const ctxOrdre = document.getElementById('chartOrdre_' + lotNum);
            if (ctxOrdre) {
                new Chart(ctxOrdre.getContext('2d'), {
                    type: 'bar',
                    data: { labels: lotData.labelsOrdre, datasets: lotData.datasetsOrdre },
                    options: chartOptions
                });
            }
        }

        // Graphique par classement
        const ctxClassement = document.getElementById('chartClassement_' + lotNum);
        if (ctxClassement) {
            new Chart(ctxClassement.getContext('2d'), {
                type: 'bar',
                data: { labels: lotData.labelsClassement, datasets: lotData.datasetsClassement },
                options: chartOptions
            });
        }
    });
    </script>
    <?php endif; ?>
</body>
</html>
