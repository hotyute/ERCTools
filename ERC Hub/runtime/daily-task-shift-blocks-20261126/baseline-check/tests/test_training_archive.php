<?php

declare(strict_types=1);

require __DIR__ . '/training-staff-fixture.php';
require __DIR__ . '/training-archive-cases.php';

trainingArchiveCases(...trainingFixture());
echo "Trainee archive/restore, inactive account links, retained history, totals, permissions and legacy backfill passed.\n";
