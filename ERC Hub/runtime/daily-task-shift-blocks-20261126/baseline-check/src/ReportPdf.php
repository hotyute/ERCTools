<?php

declare(strict_types=1);

namespace ERCHub;

/**
 * Small, dependency-free PDF report writer for the Hub's operational exports.
 * It deliberately supports the report primitives we need rather than accepting
 * arbitrary HTML, keeping exports deterministic and safe on the production host.
 */
final class ReportPdf
{
    private const NAVY = '#102A43';
    private const TEAL = '#168B7A';
    private const MUTED = '#66788A';
    private const LINE = '#DDE5EA';
    private const PALE = '#F4F7F8';
    private const CONTENT_TOP = 119;
    private const CONTENT_BOTTOM = 48;
    private const SECTION_HEIGHT = 23;

    private float $pageWidth;
    private float $pageHeight;
    private float $cursorY;
    private array $pages = [];
    private int $pageIndex = -1;
    private array $logoImage;

    private function __construct(
        private readonly string $title,
        private readonly string $subtitle,
        private readonly string $generatedLabel,
        bool $landscape = false
    ) {
        $this->pageWidth = $landscape ? 841.89 : 595.28;
        $this->pageHeight = $landscape ? 595.28 : 841.89;
        $this->logoImage = self::loadLogoImage();
        $this->newPage();
    }

    public static function testProgression(array $progression): string
    {
        $person = $progression['person'];
        $report = new self(
            'Test progression summary',
            (string) ($person['display_name'] ?: $person['username']) . '  |  @' . $person['username'],
            (string) $progression['generated_label']
        );
        $stats = $progression['stats'];
        $report->addSummary([
            ['Tests assigned', (string) $stats['tests_assigned']],
            ['Attempts', (string) $stats['attempts']],
            ['Tests passed', (string) $stats['tests_passed']],
            ['Best result', $stats['best_percentage'] === null ? 'No result' : self::number((float) $stats['best_percentage']) . '%'],
        ]);

        foreach ($progression['tests'] as $test) {
            $report->addSection((string) $test['title'], sprintf(
                '%s | %d assignment%s | pass mark %s%%',
                ucfirst(str_replace('_', ' ', (string) $test['latest_status'])),
                (int) $test['assignment_count'],
                (int) $test['assignment_count'] === 1 ? '' : 's',
                self::number((float) $test['pass_mark_percent'])
            ));
            $rows = [];
            foreach ($test['attempts'] as $attempt) {
                $result = $attempt['percentage'] === null
                    ? ucfirst(str_replace('_', ' ', (string) $attempt['status']))
                    : self::number((float) $attempt['percentage']) . '% - ' . ($attempt['passed'] ? 'Passed' : 'Not passed');
                $rows[] = [
                    '#' . $attempt['attempt_number'],
                    (string) ($attempt['finished_label'] ?: $attempt['started_label']),
                    $result,
                    ucfirst((string) ($attempt['integrity_status'] ?: 'clear')),
                ];
            }
            if ($rows === []) {
                $rows[] = ['-', (string) $test['assigned_label'], 'No completed result', '-'];
            }
            $report->addTable(
                ['Attempt', 'Date', 'Result', 'Integrity'],
                $rows,
                [58, 150, 190, 105]
            );
        }

        if ($progression['tests'] === []) {
            $report->addEmptyState('No test assignments or results have been recorded for this person.');
        }
        return $report->render();
    }

    public static function schoolIncident(array $incident, string $generatedLabel): string
    {
        $isSchool = (bool) ($incident['school_related'] ?? true);
        $categoryLabel = (string) ($incident['category_name'] ?? ($isSchool ? 'School' : 'General incidents'));
        $report = new self(
            $categoryLabel . ' report',
            match ($incident['region']) { 'uk' => 'UK', 'non_uk' => 'Non-UK', default => 'General' }
                . ' | ' . self::displayDate((string) $incident['incident_date']),
            $generatedLabel
        );
        $report->addIncidentTitle((string) ($incident['incident_title'] ?: 'Untitled draft'),
            'Report #' . $incident['id'] . ' | ' . ucfirst((string) $incident['status']));
        $report->addTable(['Source', 'Incident date', 'Country'], [[
            SchoolReportRepository::printSourceLabel($incident),
            self::displayDate((string) $incident['incident_date']),
            (string) ($incident['country'] ?: 'Not recorded'),
        ]], [205, 120, 190]);
        $report->addTable(['Local time', 'UK time', 'Date / time of source'], [[
            (string) ($incident['local_time'] ?: 'Not recorded'),
            (string) ($incident['uk_time'] ?: 'Not recorded'),
            (string) ($incident['source_date_time'] ?: 'Not recorded'),
        ]], [130, 130, 255]);
        $incidentTypes = array_map(static fn (string $type): string => SchoolReportRepository::INCIDENT_TYPES[$type] ?? $type,
            $incident['incident_types']);
        $report->addIncidentClassifications($incidentTypes);
        $response = SchoolReportRepository::LOCKDOWN_TYPES[$incident['lockdown_type']] ?? 'Not classified';
        if ($isSchool) {
            $report->addTable(['Lockdown type', 'Monthly chart category', 'School type'], [[
                $response,
                SchoolReportRepository::INCIDENT_TYPES[$incident['primary_incident_type'] ?? ''] ?? 'Not assigned',
                SchoolReportRepository::SCHOOL_PHASES[$incident['school_phase'] ?? ''] ?? 'Not assigned',
            ]], [160, 180, 175], highlightFirstValue: true);
        } else {
            $report->addTable(['Response type'], [[$response]], [515]);
        }
        $locationRows = array_map(static fn (array $location): array => [
            (string) ($location['name'] ?: ($isSchool ? 'Unnamed school' : 'Incident location')),
            (string) ($location['address'] ?: 'Address not recorded'),
        ], $incident['schools']);
        $locationHeading = $isSchool ? 'School details / country' : 'Location / country';
        if ($locationRows) {
            $report->addTable([$isSchool ? 'School' : 'Location', 'Address'], $locationRows, [170, 345], $locationHeading);
        } else {
            $report->addIncidentText($locationHeading, $isSchool ? 'No school address has been recorded.' : 'No incident address has been recorded.');
        }
        $report->addTable(['Casualties', 'Injured', 'Dead', 'Police reported', 'Police arrived'], [[
            (string) $incident['casualties_amount'], (string) $incident['casualties_injured'],
            (string) $incident['casualties_dead'], (string) ($incident['police_reported'] ?: 'Not recorded'),
            (string) ($incident['police_arrived'] ?: 'Not recorded'),
        ]], [75, 65, 65, 155, 155], 'Response and impact');
        $report->addIncidentText('Incident report', (string) ($incident['incident_report'] ?: 'No account recorded yet.'));
        $updates = array_map(static fn (array $update): string => trim($update['when'] . "\n" . $update['body']), $incident['updates']);
        $updatesText = trim(implode("\n\n", $updates));
        $report->addIncidentText('Updates', $updatesText === '' ? 'No incident updates were recorded.' : $updatesText);
        return $report->render();
    }

    public static function callLog(array $callData, string $generatedLabel): string
    {
        $report = new self(
            'Call Log summary',
            self::logScope($callData,'Shared incoming-call register'),
            $generatedLabel,
            true
        );
        $stats = $callData['stats'];
        $report->addSummary([
            ['Calls', (string) $stats['total']],
            ['Need action', (string) $stats['action']],
            ['Overdue', (string) $stats['overdue']],
            ['Completed', (string) $stats['completed']],
        ]);
        $rows = [];
        foreach ($callData['calls'] as $call) {
            $rows[] = [
                (string) $call['reference'],
                (string) $call['received_label'],
                (string) $call['caller_name'],
                (string) $call['subject'],
                (string) $call['category'],
                (string) $call['priority_label'],
                ucfirst(str_replace('_', ' ', (string) $call['status'])),
            ];
        }
        $report->addTable(
            ['Reference', 'Received', 'Caller', 'Subject', 'Category', 'Priority', 'Status'],
            $rows,
            [78, 84, 105, 210, 100, 74, 70]
        );
        if ($rows === []) {
            $report->addEmptyState('No calls were recorded in this month.');
        }
        return $report->render();
    }

    public static function itFaultLog(array $faultData, string $generatedLabel): string
    {
        $scope = 'Company IT Log';
        $report = new self(
            'IT Log summary',
            self::logScope($faultData,$scope),
            $generatedLabel,
            true
        );
        $stats = $faultData['stats'];
        $report->addSummary([
            ['Active', (string) $stats['active']],
            ['Open', (string) $stats['open']],
            ['Investigating', (string) $stats['investigating']],
            ['Resolved', (string) $stats['resolved']],
        ]);
        $rows = [];
        foreach ($faultData['faults'] as $fault) {
            $rows[] = [
                (string) $fault['reference'],
                (string) ($fault['occurred_label'] ?? $fault['created_label']),
                (string) $fault['title'],
                (string) $fault['category'],
                (string) ($fault['component'] ?: '—'),
                (string) (($fault['asset_label'] ?? $fault['asset_name']) ?: '—'),
                ucfirst((string) $fault['priority']),
                ucfirst(str_replace('_', ' ', (string) $fault['status'])),
                (string) $fault['reporter_name'],
            ];
        }
        $report->addTable(
            ['Reference', 'Date / time', 'Entry', 'Category', 'Component', 'Device', 'Impact', 'Status', 'Entered By'],
            $rows,
            [65, 72, 180, 66, 65, 58, 55, 75, 80]
        );
        if ($rows === []) {
            $report->addEmptyState('No accessible IT entries were reported in this month.');
        }
        return $report->render();
    }

    private static function logScope(array $data,string $label): string
    {
        return (string)$data['month_label'].'  |  '.$label
            . (!empty($data['selection_only'])?'  |  Selected entries only':'')
            . (!empty($data['deleted'])?'  |  Deleted entries':'');
    }

    public static function threatLevelLog(array $threatData, string $generatedLabel): string
    {
        $report = new self(
            'Threat Level Log summary',
            (string) $threatData['month_label'] . '  |  Day and night checks',
            $generatedLabel,
            true
        );
        $stats = $threatData['stats'];
        $report->addSummary([
            ['Checks recorded', (string) $stats['completed']],
            ['Due checks', (string) $stats['due']],
            ['Due checks missing', (string) $stats['missing_due']],
            ['Level changes', (string) $stats['changes']],
        ]);
        $rows = [];
        foreach ($threatData['checks'] as $check) {
            $rows[] = [
                (string) $check['check_date'],
                ucfirst((string) $check['shift']),
                (string) $check['national_level'],
                (string) $check['ni_level'],
                (string) $check['checker_name'],
                self::displayDate((string) $check['checked_at']),
                (string) ($check['note'] ?: 'No note'),
            ];
        }
        $report->addTable(
            ['Date', 'Shift', 'UK level', 'NI level', 'Checked by', 'Checked at', 'Note'],
            $rows,
            [66, 52, 92, 92, 110, 102, 206]
        );
        if ($rows === []) {
            $report->addEmptyState('No threat-level checks were recorded in this month.');
        }
        return $report->render();
    }

    public static function appraisal(array $detail, string $generatedLabel): string
    {
        $appraisal = $detail['appraisal'];
        $report = new self(
            'Appraisal summary',
            (string) $appraisal['subject_name'] . '  |  ' . (string) $appraisal['period_label'],
            $generatedLabel
        );
        $report->addSummary([
            ['Overall grade', trim((string) ($appraisal['overall_grade_code'] ?? '') . ' ' . (string) ($appraisal['overall_grade_name'] ?? 'Not graded'))],
            ['Status', (string) $appraisal['status_label']],
            ['Reviewer', (string) $appraisal['reviewer_name']],
            ['Objectives', (string) count($detail['objectives'])],
        ]);

        $report->addSection('Review details', (string) $appraisal['subject_position'] . ' | @' . (string) $appraisal['subject_username']);
        $report->addTable(
            ['Review period', 'Meeting', 'Acknowledged', 'Finalised'],
            [[
                (string) $appraisal['period_label'],
                self::displayDate((string) ($appraisal['meeting_at'] ?? '')),
                self::displayDate((string) ($appraisal['employee_acknowledged_at'] ?? '')),
                self::displayDate((string) ($appraisal['finalised_at'] ?? '')),
            ]],
            [145, 125, 125, 120]
        );

        $report->addSection('Performance summary');
        $report->addTable(['Summary'], [[(string) ($appraisal['summary'] ?: 'Nothing recorded.')]], [515]);
        $report->addSection('Achievements and development');
        $report->addTable(
            ['Achievements', 'Development and support'],
            [[
                (string) ($appraisal['achievements'] ?: 'Nothing recorded.'),
                (string) ($appraisal['development_needs'] ?: 'Nothing recorded.'),
            ]],
            [257.5, 257.5]
        );

        $ratingRows = [];
        foreach ($detail['ratings'] as $rating) {
            $ratingRows[] = [
                (string) $rating['criterion_name'],
                trim((string) ($rating['grade_code'] ?? '') . ' ' . (string) ($rating['grade_name'] ?? 'Not graded')),
                (string) ($rating['manager_comment'] ?: 'No supporting comment recorded.'),
            ];
        }
        $report->addSection('Graded criteria', count($ratingRows) . ' rated area' . (count($ratingRows) === 1 ? '' : 's'));
        $report->addTable(['Criterion', 'Grade', 'Evidence / comment'], $ratingRows, [170, 115, 230]);
        if ($ratingRows === []) {
            $report->addEmptyState('No graded criteria were recorded.');
        }

        $objectiveRows = [];
        foreach ($detail['objectives'] as $objective) {
            $objectiveRows[] = [
                (string) $objective['title'],
                ucfirst(str_replace('_', ' ', (string) $objective['status'])),
                self::displayDate((string) ($objective['due_date'] ?? '')),
                implode(' | ', array_values(array_filter([
                    (string) ($objective['description'] ?? ''),
                    (string) ($objective['success_measure'] ?? ''),
                    (string) ($objective['employee_update'] ?? ''),
                ]))) ?: 'No further detail recorded.',
            ];
        }
        $report->addSection('Objectives', count($objectiveRows) . ' objective' . (count($objectiveRows) === 1 ? '' : 's'));
        $report->addTable(['Objective', 'Status', 'Due', 'Detail / measure / progress'], $objectiveRows, [155, 75, 80, 205]);
        if ($objectiveRows === []) {
            $report->addEmptyState('No objectives were recorded.');
        }

        $report->addSection('Employee response');
        $report->addTable(
            ['Acknowledgement', 'Employee comment'],
            [[
                $appraisal['employee_acknowledged_at'] ? 'Acknowledged ' . self::displayDate((string) $appraisal['employee_acknowledged_at']) : 'Not yet acknowledged',
                (string) ($appraisal['employee_comment'] ?: 'No employee comment recorded.'),
            ]],
            [155, 360]
        );
        return $report->render();
    }

    private function newPage(): void
    {
        $this->pages[] = [];
        $this->pageIndex++;
        $this->rect(0, $this->pageHeight - 11, $this->pageWidth, 11, self::TEAL);
        $this->pages[$this->pageIndex][] = sprintf(
            'q 90 0 0 64 40 %.2F cm /AgLogo Do Q',
            $this->pageHeight - 89
        );
        $this->text(142, $this->pageHeight - 43, $this->title, 18, true, self::NAVY);
        $this->text(142, $this->pageHeight - 61, $this->subtitle, 8.5, false, self::MUTED);
        $this->line(40, $this->pageHeight - 95, $this->pageWidth - 40, $this->pageHeight - 95, self::LINE, 0.7);
        $this->cursorY = $this->pageHeight - self::CONTENT_TOP;
    }

    private static function loadLogoImage(): array
    {
        $png = @file_get_contents(dirname(__DIR__) . '/public/assets/ag-lockdown-logo.png');
        if (!is_string($png) || substr($png, 0, 8) !== "\x89PNG\r\n\x1a\n") {
            throw new \RuntimeException('The AG logo could not be loaded for the PDF report.');
        }
        $offset = 8;
        $length = strlen($png);
        $width = 0;
        $height = 0;
        $idat = '';
        while ($offset + 12 <= $length) {
            $chunkLength = unpack('N', substr($png, $offset, 4))[1];
            if ($offset + 12 + $chunkLength > $length) {
                throw new \RuntimeException('The AG logo PNG is incomplete.');
            }
            $type = substr($png, $offset + 4, 4);
            $data = substr($png, $offset + 8, $chunkLength);
            if ($type === 'IHDR') {
                $width = unpack('N', substr($data, 0, 4))[1];
                $height = unpack('N', substr($data, 4, 4))[1];
                if (strlen($data) !== 13 || ord($data[8]) !== 8 || ord($data[9]) !== 2
                    || ord($data[10]) !== 0 || ord($data[11]) !== 0 || ord($data[12]) !== 0) {
                    throw new \RuntimeException('The AG logo must be an 8-bit RGB PNG for PDF export.');
                }
            } elseif ($type === 'IDAT') {
                $idat .= $data;
            } elseif ($type === 'IEND') {
                break;
            }
            $offset += 12 + $chunkLength;
        }
        if ($width < 1 || $height < 1 || $idat === '') {
            throw new \RuntimeException('The AG logo PNG has no usable image data.');
        }
        return ['width' => $width, 'height' => $height, 'data' => $idat];
    }

    private function addSummary(array $items): void
    {
        $this->ensureSpace(58);
        $gap = 8.0;
        $available = $this->pageWidth - 80;
        $width = ($available - ($gap * (count($items) - 1))) / max(1, count($items));
        foreach (array_values($items) as $index => [$label, $value]) {
            $x = 40 + ($index * ($width + $gap));
            $this->rect($x, $this->cursorY - 45, $width, 45, self::PALE);
            $this->text($x + 10, $this->cursorY - 18, (string) $value, 15, true, self::NAVY);
            $this->text($x + 10, $this->cursorY - 33, (string) $label, 7.5, false, self::MUTED);
        }
        $this->cursorY -= 62;
    }

    private function addSection(string $heading, string $meta = ''): void
    {
        $this->ensureSpace(48);
        $this->text(40, $this->cursorY, $heading, 11, true, self::NAVY);
        if ($meta !== '') {
            $this->text(40, $this->cursorY - 15, $meta, 7.5, false, self::MUTED);
        }
        $this->cursorY -= $meta === '' ? self::SECTION_HEIGHT : 36;
    }

    private function addEmptyState(string $message): void
    {
        $this->ensureSpace(55);
        $this->rect(40, $this->cursorY - 42, $this->pageWidth - 80, 42, self::PALE);
        $this->text(52, $this->cursorY - 25, $message, 9, false, self::MUTED);
        $this->cursorY -= 54;
    }

    private function addIncidentTitle(string $title, string $meta): void
    {
        foreach ($this->wrap($title, ($this->pageWidth - 80) * .52, 16) as $line) {
            $this->text(40, $this->cursorY, $line, 16, true, self::NAVY);
            $this->cursorY -= 20;
        }
        $this->text(40, $this->cursorY + 3, $meta, 8, false, self::MUTED);
        $this->cursorY -= 16;
    }

    private function addIncidentClassifications(array $types): void
    {
        $heading = 'Incident classification';
        if ($types === []) {
            $this->addIncidentText($heading, 'Not classified');
            return;
        }

        $fontSize = 12.2;
        $lineHeight = 18.2;
        foreach ($types as $index => $type) {
            $lines = $this->wrap($type, $this->pageWidth - 80, $fontSize);
            $height = count($lines) * $lineHeight;
            if ($index === 0 || $this->cursorY - $height < self::CONTENT_BOTTOM) {
                $this->ensureSpace(self::SECTION_HEIGHT + $height);
                $this->addSection($index === 0 ? $heading : $heading . ' (continued)');
            }
            foreach ($lines as $line) {
                if ($this->cursorY - $lineHeight < self::CONTENT_BOTTOM) {
                    $this->newPage();
                    $this->addSection($heading . ' (continued)');
                }
                $this->text(40, $this->cursorY - $fontSize, $line, $fontSize, true, self::NAVY);
                $this->cursorY -= $lineHeight;
            }
            $this->cursorY -= 4;
        }
        $this->cursorY -= 6;
    }

    private function addIncidentText(string $heading, string $body): void
    {
        $paragraphs = SchoolReportRepository::narrativeParagraphs($body) ?: ['-'];
        foreach ($paragraphs as $index => $paragraph) {
            $lines = [];
            foreach (explode("\n", $paragraph) as $line) {
                array_push($lines, ...$this->wrap($line, $this->pageWidth - 85, 9.5));
            }
            $height = count($lines) * 14 + 7;
            $keep = $height <= $this->pageHeight - self::CONTENT_TOP - self::CONTENT_BOTTOM - self::SECTION_HEIGHT ? $height : 49;
            if ($index === 0) {
                $this->ensureSpace(self::SECTION_HEIGHT + $keep);
                $this->addSection($heading);
            } elseif ($this->cursorY - $keep < self::CONTENT_BOTTOM) {
                $this->newPage();
                $this->addSection($heading . ' (continued)');
            }
            foreach ($lines as $line) {
                if ($this->cursorY - 15 < self::CONTENT_BOTTOM) {
                    $this->newPage();
                    $this->addSection($heading . ' (continued)');
                }
                $this->text(40, $this->cursorY, $line, 9.5, false, '#34495E');
                $this->cursorY -= 14;
            }
            $this->cursorY -= 7;
        }
        $this->cursorY -= 9;
    }

    private function addParagraph(string $body): void
    {
        $paragraphs = preg_split('/\n+/u', trim($body)) ?: [];
        foreach ($paragraphs as $paragraph) {
            foreach ($this->wrap($paragraph, $this->pageWidth - 85, 9) as $line) {
                $this->ensureSpace(15);
                $this->text(42, $this->cursorY, $line, 9, false, '#34495E');
                $this->cursorY -= 13;
            }
            $this->cursorY -= 7;
        }
        $this->cursorY -= 5;
    }

    private function addTable(array $headers, array $rows, array $widths, string $section = '', bool $highlightFirstValue = false): void
    {
        if ($rows === []) {
            return;
        }
        $drawHeader = function () use ($headers, $widths): void {
            $this->rect(40, $this->cursorY - 22, array_sum($widths), 22, self::NAVY);
            $x = 40;
            foreach ($headers as $index => $header) {
                $this->text($x + 5, $this->cursorY - 14, (string) $header, 7, true, '#FFFFFF');
                $x += $widths[$index];
            }
            $this->cursorY -= 22;
        };

        $fontSizes = array_fill(0, count($headers), 7.2);
        if ($highlightFirstValue) $fontSizes[0] = 9.2;
        foreach (array_values($rows) as $rowIndex => $row) {
            $wrapped = [];
            $rowHeight = 21.0;
            foreach ($headers as $index => $_) {
                $fontSize = $fontSizes[$index];
                $wrapped[$index] = $this->wrap((string) ($row[$index] ?? ''), $widths[$index] - 10, $fontSize);
                $rowHeight = max($rowHeight, 9.0 + count($wrapped[$index]) * ($fontSize + 1));
            }
            if ($rowIndex === 0) {
                $this->ensureSpace(22 + $rowHeight + ($section === '' ? 0 : self::SECTION_HEIGHT));
                if ($section !== '') $this->addSection($section);
                $drawHeader();
            } elseif ($this->cursorY - $rowHeight < self::CONTENT_BOTTOM) {
                $this->newPage();
                $drawHeader();
            }
            if ($rowIndex % 2 === 1) {
                $this->rect(40, $this->cursorY - $rowHeight, array_sum($widths), $rowHeight, self::PALE);
            }
            if ($highlightFirstValue) {
                $this->rect(42, $this->cursorY - $rowHeight + 2, $widths[0] - 4, $rowHeight - 4, '#EFF4F5');
            }
            $x = 40;
            foreach ($headers as $index => $_) {
                $fontSize = $fontSizes[$index];
                foreach ($wrapped[$index] as $lineIndex => $line) {
                    $y = $this->cursorY - $fontSize - 4.8 - $lineIndex * ($fontSize + 1);
                    $this->text($x + 5, $y, $line, $fontSize, $index === 0, $index === 0 ? self::NAVY : '#34495E');
                }
                $x += $widths[$index];
            }
            $this->line(40, $this->cursorY - $rowHeight, 40 + array_sum($widths), $this->cursorY - $rowHeight, self::LINE, 0.35);
            $this->cursorY -= $rowHeight;
        }
        $this->cursorY -= 18;
    }

    private function ensureSpace(float $height): void
    {
        if ($this->cursorY - $height < self::CONTENT_BOTTOM) {
            $this->newPage();
        }
    }

    private function wrap(string $value, float $width, float $fontSize): array
    {
        $value = preg_replace('/\s+/u', ' ', trim($value)) ?? '';
        if ($value === '') {
            return ['-'];
        }
        $maxChars = max(4, (int) floor($width / ($fontSize * 0.49)));
        $words = preg_split('/\s+/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = [];
        $line = '';
        foreach ($words as $word) {
            while (mb_strlen($word) > $maxChars) {
                if ($line !== '') {
                    $lines[] = $line;
                    $line = '';
                }
                $lines[] = mb_substr($word, 0, $maxChars - 1) . '-';
                $word = mb_substr($word, $maxChars - 1);
            }
            $candidate = $line === '' ? $word : $line . ' ' . $word;
            if (mb_strlen($candidate) <= $maxChars) {
                $line = $candidate;
            } else {
                $lines[] = $line;
                $line = $word;
            }
        }
        if ($line !== '') {
            $lines[] = $line;
        }
        return $lines ?: ['-'];
    }

    private function text(float $x, float $y, string $value, float $size, bool $bold, string $colour): void
    {
        [$r, $g, $b] = $this->rgb($colour);
        $font = $bold ? 'F2' : 'F1';
        $safe = $this->pdfText($value);
        $this->pages[$this->pageIndex][] = sprintf(
            "%.3F %.3F %.3F rg BT /%s %.2F Tf 1 0 0 1 %.2F %.2F Tm (%s) Tj ET",
            $r, $g, $b, $font, $size, $x, $y, $safe
        );
    }

    private function rect(float $x, float $y, float $width, float $height, string $colour): void
    {
        [$r, $g, $b] = $this->rgb($colour);
        $this->pages[$this->pageIndex][] = sprintf(
            '%.3F %.3F %.3F rg %.2F %.2F %.2F %.2F re f',
            $r, $g, $b, $x, $y, $width, $height
        );
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $colour, float $width): void
    {
        [$r, $g, $b] = $this->rgb($colour);
        $this->pages[$this->pageIndex][] = sprintf(
            '%.3F %.3F %.3F RG %.2F w %.2F %.2F m %.2F %.2F l S',
            $r, $g, $b, $width, $x1, $y1, $x2, $y2
        );
    }

    private function render(): string
    {
        $pageCount = count($this->pages);
        $objects = ['', '', '', ''];
        $logoObjectId = count($objects) + 1;
        $logoData = $this->logoImage['data'];
        $objects[] = sprintf(
            '<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 3 /BitsPerComponent 8 /Columns %d >> /Length %d >>',
            $this->logoImage['width'],
            $this->logoImage['height'],
            $this->logoImage['width'],
            strlen($logoData)
        ) . "\nstream\n" . $logoData . "\nendstream";
        $pageObjectIds = [];
        foreach ($this->pages as $index => $commands) {
            $footer = $commands;
            [$r, $g, $b] = $this->rgb(self::MUTED);
            $footer[] = sprintf(
                "%.3F %.3F %.3F rg BT /F1 7 Tf 1 0 0 1 40 24 Tm (%s) Tj ET",
                $r, $g, $b, $this->pdfText('Generated ' . $this->generatedLabel)
            );
            $pageLabel = 'Page ' . ($index + 1) . ' of ' . $pageCount;
            $footer[] = sprintf(
                "%.3F %.3F %.3F rg BT /F1 7 Tf 1 0 0 1 %.2F 24 Tm (%s) Tj ET",
                $r, $g, $b, $this->pageWidth - 86, $this->pdfText($pageLabel)
            );
            $stream = implode("\n", $footer) . "\n";
            $streamId = count($objects) + 1;
            $objects[] = '<< /Length ' . strlen($stream) . " >>\nstream\n" . $stream . 'endstream';
            $pageId = count($objects) + 1;
            $objects[] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> /XObject << /AgLogo %d 0 R >> >> /Contents %d 0 R >>',
                $this->pageWidth,
                $this->pageHeight,
                $logoObjectId,
                $streamId
            );
            $pageObjectIds[] = $pageId;
        }

        $objects[0] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[1] = '<< /Type /Pages /Count ' . count($pageObjectIds) . ' /Kids [' . implode(' ', array_map(static fn (int $id): string => $id . ' 0 R', $pageObjectIds)) . '] >>';
        $objects[2] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($index = 1; $index <= count($objects); $index++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$index]);
        }
        $pdf .= 'trailer << /Size ' . (count($objects) + 1) . ' /Root 1 0 R >>' . "\n";
        $pdf .= 'startxref' . "\n" . $xref . "\n%%EOF";
        return $pdf;
    }

    private function pdfText(string $value): string
    {
        $value = preg_replace('/[\r\n\t]+/u', ' ', $value) ?? '';
        $encoded = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);
        if ($encoded === false) {
            $encoded = preg_replace('/[^\x20-\x7E]/', '?', $value) ?? '';
        }
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $encoded);
    }

    private function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        ];
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }

    private static function displayDate(string $value): string
    {
        if (trim($value) === '') {
            return 'Not set';
        }
        try {
            $date = new \DateTimeImmutable($value);
            return str_contains($value, 'T') ? $date->format('j M Y, H:i') : $date->format('j M Y');
        } catch (\Throwable) {
            return $value;
        }
    }
}
