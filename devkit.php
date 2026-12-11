<?php

declare(strict_types=1);

// KaririCode Devkit (kcode) installs the toolchain into .kcode/ and runs it
// with the configs committed at the root (ADR-010). Versions are exact,
// so every run uses the toolchain the gates were last verified with (§32).
// The profile is explicit: since 1.4.0 the kariricode profile is chosen from
// the package prefix only as a compatibility bridge.
return [
    'quality_profile' => 'kariricode',
    'root_configs' => true,
    // Same OPcache workload as ADR-021. The Devkit checks absolute counts
    // on its recorded PHP version. ADR-021 also checks ratios on all corpora.
    'performance' => [
        'benchmarks' => [
            'parser-nikic' => ['script' => 'tools/quality/devkit-instructions.php'],
        ],
        'modes' => ['opcache'],
        'tolerance' => 0.01,
        'instruction_baseline' => 'tools/quality/devkit-instructions.json',
    ],
    'tools' => [
        'phpunit' => '11.5.56',
        'phpstan' => '2.3.7',
        'phpstan/phpstan-strict-rules' => '2.1.2',
        'phpstan/phpstan-phpunit' => '2.1.4',
        'psalm' => '6.19.1',
        'php-cs-fixer' => '3.95.27',
        'infection/infection' => '0.35.10',
        'tomasvotruba/cognitive-complexity' => '1.2.0',
    ],
];
