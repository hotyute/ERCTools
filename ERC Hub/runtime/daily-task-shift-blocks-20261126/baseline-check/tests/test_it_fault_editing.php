<?php

declare(strict_types=1);

require __DIR__ . '/test_log_selection.php';
require __DIR__ . '/it-fault-editing-cases.php';
itFaultEditingCases($db, $faults);
echo "IT editing: admins/powered managers, other reporters, ownership boundaries, full before/after history, stale/no-op edits, legacy values, validation, deletion and atomic rollback passed.\n";
