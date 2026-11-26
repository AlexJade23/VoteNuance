<?php
/**
 * Fonctions communes pour generer et envoyer des fichiers Excel (.xlsx)
 * avec PhpSpreadsheet (utilisees par scrutin-export.php et votes-export.php)
 */

require_once __DIR__ . '/vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

const XLSX_STYLE_HEADER = [
    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
    'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '667EEA']],
];
const XLSX_STYLE_BOLD = ['font' => ['bold' => true]];

/**
 * Ecrit un texte en forcant le type chaine : pas d'interpretation en formule
 * (texte commencant par "="), nombre ou date. Retire les caracteres de
 * controle interdits et les sequences UTF-8 invalides.
 */
function xlsxText($sheet, $col, $row, $value) {
    $value = (string)($value ?? '');
    $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
    $sheet->setCellValueExplicit([$col, $row], $value, DataType::TYPE_STRING);
}

function xlsxNumber($sheet, $col, $row, $value) {
    $sheet->setCellValueExplicit([$col, $row], $value, DataType::TYPE_NUMERIC);
}

/** Formule Excel en notation A1, ex: "=SUM(B2:H2)" */
function xlsxFormula($sheet, $col, $row, $formula) {
    $sheet->setCellValueExplicit([$col, $row], $formula, DataType::TYPE_FORMULA);
}

function xlsxStyle($sheet, $col, $row, array $style) {
    $sheet->getStyle([$col, $row])->applyFromArray($style);
}

/** Largeurs en points (comme l'ancien export XML) converties en largeur Excel */
function xlsxWidths($sheet, array $widthsPt) {
    foreach ($widthsPt as $i => $pt) {
        $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i + 1))->setWidth(round($pt / 6, 1));
    }
}

/** Ligne d'en-tete (ligne 1), style "Header" par defaut */
function xlsxHeader($sheet, array $labels, array $style = XLSX_STYLE_HEADER) {
    foreach ($labels as $i => $label) {
        xlsxText($sheet, $i + 1, 1, $label);
    }
    $lastCol = Coordinate::stringFromColumnIndex(count($labels));
    $sheet->getStyle("A1:{$lastCol}1")->applyFromArray($style);
}

/** Lettre de colonne a partir d'un index 1-based (1 => A) */
function xlsxCol($index) {
    return Coordinate::stringFromColumnIndex($index);
}

/** Envoie le classeur au navigateur en telechargement et termine le script */
function xlsxSend(Spreadsheet $spreadsheet, $basename) {
    $spreadsheet->setActiveSheetIndex(0);
    $filename = preg_replace('/[^A-Za-z0-9_.-]/', '_', $basename) . '.xlsx';

    // Supprimer toute sortie parasite (warnings, espaces) qui corromprait le fichier
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: max-age=0');

    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    exit;
}
