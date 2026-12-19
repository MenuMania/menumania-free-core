<?php

declare(strict_types=1);

$reportPath = $argv[1] ?? 'coverage.xml';
$minimumPercent = 80.0;

if (!is_file($reportPath) || !is_readable($reportPath)) {
    fwrite(STDERR, "Coverage report is missing or unreadable: {$reportPath}\n");
    exit(2);
}

$document = new DOMDocument();
if (!$document->load($reportPath)) {
    fwrite(STDERR, "Coverage report is not valid XML.\n");
    exit(2);
}

$xpath = new DOMXPath($document);
$metrics = $xpath->query('/coverage/project/metrics')->item(0);
if (!$metrics instanceof DOMElement) {
    fwrite(STDERR, "Project-level coverage metrics are missing.\n");
    exit(2);
}

$totalStatements = (int) $metrics->getAttribute('statements');
$coveredStatements = (int) $metrics->getAttribute('coveredstatements');

if ($totalStatements < 1 || $coveredStatements < 0 || $coveredStatements > $totalStatements) {
    fwrite(STDERR, "Coverage statement counts are invalid.\n");
    exit(2);
}

$coveragePercent = ($coveredStatements / $totalStatements) * 100;
printf(
    "Statement coverage: %.2f%% (%d/%d); required minimum: %.2f%%\n",
    $coveragePercent,
    $coveredStatements,
    $totalStatements,
    $minimumPercent
);

if ($coveragePercent + 0.000001 < $minimumPercent) {
    fwrite(STDERR, "Coverage is below the required minimum.\n");
    exit(1);
}
