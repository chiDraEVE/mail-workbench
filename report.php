<?php
declare(strict_types=1);

$localSettings = [];
$envFile = __DIR__ . '/.env';
if (is_readable($envFile)) {
    $parsedSettings = @parse_ini_file($envFile, false, INI_SCANNER_RAW);
    if (is_array($parsedSettings)) {
        $localSettings = $parsedSettings;
    }
}

$reportSetting = static function (string $name) use ($localSettings): ?string {
    $environmentValue = getenv($name);
    if ($environmentValue !== false) {
        return $environmentValue;
    }
    $localValue = $localSettings[$name] ?? null;
    return is_string($localValue) ? $localValue : null;
};

$apiKey = $reportSetting('TRELLO_API_KEY');
$apiToken = $reportSetting('TRELLO_API_TOKEN');
$configuredBoardId = $reportSetting('TRELLO_BOARD_ID');
$databaseHost = $reportSetting('DB_HOST') ?? 'localhost';
$databasePort = $reportSetting('DB_PORT') ?? '3306';
$databaseName = $reportSetting('DB_NAME');
$databaseUser = $reportSetting('DB_USER');
$databasePassword = $reportSetting('DB_PASSWORD');
$reportError = null;
$reportWarnings = [];
$reportRows = [];
$monthlyApplications = [];
$startMonth = $_GET['from'] ?? '2026-08';
$startMonth = is_string($startMonth) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $startMonth) ? $startMonth : '2026-08';
if ($startMonth < '2026-08') {
    $startMonth = '2026-08';
}

if (!$apiKey || !$apiToken || !$configuredBoardId) {
    $reportError = 'TRELLO_API_KEY, TRELLO_API_TOKEN oder TRELLO_BOARD_ID fehlt in der Umgebung.';
} elseif (!$databaseName || !$databaseUser || $databasePassword === null || trim($databasePassword) === '') {
    $reportError = 'DB_NAME, DB_USER oder DB_PASSWORD fehlt in der Umgebung.';
} else {
    try {
        $dsn = sprintf(
            'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
            $databaseHost,
            $databasePort,
            $databaseName
        );
        $connection = new PDO($dsn, $databaseUser, $databasePassword, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_report_entry') {
            $entryId = filter_var($_POST['entry_id'] ?? null, FILTER_VALIDATE_INT);
            $cardId = trim((string) ($_POST['trello_card_id'] ?? ''));
            $title = trim((string) ($_POST['title'] ?? ''));
            $appliedAt = trim((string) ($_POST['applied_at'] ?? ''));
            $company = trim((string) ($_POST['company'] ?? ''));
            $location = trim((string) ($_POST['location'] ?? ''));
            $rejectionAt = trim((string) ($_POST['rejection_at'] ?? ''));
            if ($title === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $appliedAt)
                || $appliedAt < '2026-08-01'
                || ($rejectionAt !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $rejectionAt) || $rejectionAt < '2026-08-01'))) {
                throw new RuntimeException('Bitte Titel und gültiges Bewerbungsdatum angeben.');
            }
            $values = [
                ':card' => $cardId !== '' ? $cardId : null,
                ':title' => $title,
                ':company' => $company !== '' ? $company : null,
                ':location' => $location !== '' ? $location : null,
                ':applied' => $appliedAt,
                ':rejection' => $rejectionAt !== '' ? $rejectionAt : null,
                ':url' => trim((string) ($_POST['trello_url'] ?? '')) ?: null,
            ];
            if ($entryId && $entryId > 0) {
                $values[':id'] = $entryId;
                $saveEntry = $connection->prepare('UPDATE application_report_entries SET trello_card_id=:card, title=:title, company_name=:company, location=:location, applied_at=:applied, rejection_at=:rejection, trello_url=:url WHERE id=:id');
            } else {
                $saveEntry = $connection->prepare('INSERT INTO application_report_entries (trello_card_id, title, company_name, location, applied_at, rejection_at, trello_url) VALUES (:card, :title, :company, :location, :applied, :rejection, :url)');
            }
            $saveEntry->execute($values);
            header('Location: report.php?' . http_build_query(['from' => $startMonth, 'saved' => '1']));
            exit;
        }

        $board = trelloReportRequest(
            'GET', 'boards/' . rawurlencode($configuredBoardId),
            $apiKey, $apiToken,
            ['fields' => 'id,name']
        );
        $boardId = (string) ($board['id'] ?? '');
        if ($boardId === '') {
            throw new RuntimeException('Die konfigurierte Trello-Board-Kennung konnte nicht aufgelöst werden.');
        }

        $lists = trelloReportRequest(
            'GET', 'boards/' . rawurlencode($boardId) . '/lists',
            $apiKey, $apiToken,
            ['filter' => 'all', 'fields' => 'id,name,closed']
        );
        $targetLists = [];
        foreach ($lists as $list) {
            $listName = reportLowercase(trim((string) ($list['name'] ?? '')));
            if ($listName === 'bewerbung raus') {
                $targetLists['application'] = $list;
            } elseif ($listName === 'absagen') {
                $targetLists['rejection'] = $list;
            }
        }

        foreach (['application' => 'Bewerbung raus', 'rejection' => 'Absagen'] as $kind => $listName) {
            if (!isset($targetLists[$kind])) {
                $reportWarnings[] = 'Die Trello-Liste „' . $listName . '“ wurde auf dem konfigurierten Board nicht gefunden.';
            }
        }

        $applicationListId = (string) ($targetLists['application']['id'] ?? '');
        $rejectionListId = (string) ($targetLists['rejection']['id'] ?? '');
        foreach ($targetLists as $kind => $targetList) {
                $cards = trelloReportRequest(
                    'GET', 'lists/' . rawurlencode((string) $targetList['id']) . '/cards',
                    $apiKey, $apiToken,
                    [
                        'filter' => 'all',
                        'limit' => 1000,
                        'fields' => 'id,name,idList,closed,url,shortUrl,shortLink',
                        'actions' => 'createCard,updateCard:idList',
                        'actions_limit' => 300,
                        'action_fields' => 'data,type,date',
                    ]
                );

                foreach ($cards as $card) {
                    $cardId = (string) ($card['id'] ?? '');
                    if ($cardId === '') {
                        continue;
                    }
                    $actions = is_array($card['actions'] ?? null) ? $card['actions'] : [];
                    $applicationAction = $applicationListId !== ''
                        ? findReportListEntry($actions, $applicationListId)
                        : null;
                    $rejectionAction = $rejectionListId !== ''
                        ? findReportListEntry($actions, $rejectionListId)
                        : null;
                    $reportRows[$cardId] = [
                        'card' => $card,
                        'application' => $applicationAction,
                        'rejection' => $rejectionAction,
                        'current_kind' => $kind,
                    ];
                }
        }

        if ($reportRows !== []) {
            $cardPlaceholders = [];
            $jobParameters = [':board_id' => $boardId];
            foreach (array_keys($reportRows) as $index => $cardId) {
                $placeholder = ':card_' . $index;
                $cardPlaceholders[] = $placeholder;
                $jobParameters[$placeholder] = $cardId;
            }
            $jobStatement = $connection->prepare(
                'SELECT jtc.trello_card_id, j.id AS job_id, j.title, c.name AS company_name,
                        j.location, latest_publication.url AS latest_url
                 FROM job_trello_cards AS jtc
                 JOIN jobs AS j ON j.id=jtc.job_id
                 LEFT JOIN companies AS c ON c.id=j.employer_company_id
                 LEFT JOIN job_publications AS latest_publication
                    ON latest_publication.id=(
                        SELECT MAX(publication.id)
                        FROM job_publications AS publication
                        WHERE publication.job_id=j.id
                    )
                 WHERE jtc.trello_board_id=:board_id
                   AND jtc.trello_card_id IN (' . implode(', ', $cardPlaceholders) . ')'
            );
            $jobStatement->execute($jobParameters);
            $jobsByCard = [];
            foreach ($jobStatement->fetchAll() as $job) {
                $jobsByCard[(string) $job['trello_card_id']][] = $job;
            }

            $expandedRows = [];
            foreach ($reportRows as $cardId => $row) {
                $jobs = $jobsByCard[$cardId] ?? [null];
                foreach ($jobs as $job) {
                    $row['job'] = $job;
                    $expandedRows[] = $row;
                }
            }
            $reportRows = $expandedRows;
        }

        $entryStatement = $connection->query('SELECT * FROM application_report_entries ORDER BY applied_at DESC, id DESC');
        $entriesByCard = [];
        $manualEntries = [];
        foreach ($entryStatement->fetchAll() as $entry) {
            if (!empty($entry['trello_card_id'])) {
                $entriesByCard[(string) $entry['trello_card_id']] = $entry;
            } else {
                $manualEntries[] = $entry;
            }
        }
        foreach ($reportRows as &$row) {
            $cardId = (string) ($row['card']['id'] ?? '');
            $entry = $entriesByCard[$cardId] ?? null;
            $row['entry'] = $entry;
            if ($entry !== null) {
                $row['application']['date'] = $entry['applied_at'] . 'T12:00:00+01:00';
                $row['rejection'] = $entry['rejection_at'] !== null ? ['date' => $entry['rejection_at'] . 'T12:00:00+01:00'] : null;
                $row['job'] = array_merge(is_array($row['job']) ? $row['job'] : [], [
                    'title' => $entry['title'],
                    'company_name' => $entry['company_name'],
                    'location' => $entry['location'],
                ]);
            }
        }
        unset($row);
        foreach ($manualEntries as $entry) {
            $reportRows[] = [
                'card' => ['id' => '', 'name' => $entry['title'], 'url' => $entry['trello_url'], 'shortUrl' => $entry['trello_url']],
                'application' => ['date' => $entry['applied_at'] . 'T12:00:00+01:00'],
                'rejection' => $entry['rejection_at'] !== null ? ['date' => $entry['rejection_at'] . 'T12:00:00+01:00'] : null,
                'current_kind' => 'application', 'job' => ['title' => $entry['title'], 'company_name' => $entry['company_name'], 'location' => $entry['location'], 'latest_url' => ''],
                'entry' => $entry, 'manual' => true,
            ];
        }

        $startDate = $startMonth . '-01';
        $reportRows = array_values(array_filter($reportRows, static function (array $row) use ($startDate): bool {
            $applied = (string) ($row['application']['date'] ?? '');
            return $applied !== '' && substr($applied, 0, 10) >= $startDate;
        }));

        usort($reportRows, static function (array $left, array $right): int {
            $dateOrder = strcmp(
                (string) ($right['application']['date'] ?? ''),
                (string) ($left['application']['date'] ?? '')
            );
            if ($dateOrder !== 0) {
                return $dateOrder;
            }
            return strcasecmp(
                (string) ($left['job']['title'] ?? $left['card']['name'] ?? ''),
                (string) ($right['job']['title'] ?? $right['card']['name'] ?? '')
            );
        });

        foreach ($reportRows as $row) {
            $applicationDate = $row['application']['date'] ?? null;
            if (!is_string($applicationDate) || $applicationDate === '') {
                continue;
            }
            try {
                $month = (new DateTimeImmutable($applicationDate))->setTimezone(new DateTimeZone('Europe/Berlin'))->format('Y-m');
                $monthlyApplications[$month][(string) ($row['entry']['id'] ?? $row['card']['id'] ?? '')] = true;
            } catch (Exception $exception) {
                continue;
            }
        }
    } catch (PDOException $exception) {
        error_log('Mail Workbench report database query failed: ' . $exception->getMessage());
        $reportError = 'Die lokale Datenbank konnte für den Bewerbungsreport nicht gelesen werden. Falls das Update noch fehlt: database/migrations/005_application_report_entries.sql einspielen.';
    } catch (RuntimeException $exception) {
        $reportError = $exception->getMessage();
    }
}

function reportEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function reportLowercase(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
}

function trelloReportRequest(string $method, string $path, string $apiKey, string $apiToken, array $parameters = []): array
{
    $query = http_build_query(array_merge(['key' => $apiKey, 'token' => $apiToken], $parameters));
    $context = stream_context_create([
        'http' => [
            'method' => strtoupper($method),
            'header' => "Accept: application/json\r\n",
            'timeout' => 20,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents('https://api.trello.com/1/' . ltrim($path, '/') . '?' . $query, false, $context);
    $statusLine = $http_response_header[0] ?? '';
    if (!preg_match('/\s(\d{3})\s/', $statusLine, $matches)) {
        throw new RuntimeException('Keine HTTP-Antwort von Trello erhalten.');
    }
    $status = (int) $matches[1];
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('Trello antwortete mit HTTP ' . $status . '.');
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        throw new RuntimeException('Trello lieferte keine gültige JSON-Antwort.');
    }
    return $data;
}

function findReportListEntry(array $actions, string $listId): ?array
{
    $entry = null;
    foreach ($actions as $action) {
        $data = $action['data'] ?? [];
        $enteredListId = null;
        if (($action['type'] ?? '') === 'updateCard') {
            $enteredListId = $data['listAfter']['id'] ?? null;
        } elseif (($action['type'] ?? '') === 'createCard') {
            $enteredListId = $data['list']['id'] ?? null;
        }
        if ((string) $enteredListId !== $listId) {
            continue;
        }
        if ($entry === null || strcmp((string) ($action['date'] ?? ''), (string) ($entry['date'] ?? '')) > 0) {
            $entry = $action;
        }
    }
    return $entry;
}

function reportDate(?array $action): string
{
    $date = $action['date'] ?? null;
    if (!is_string($date) || $date === '') {
        return 'Kein Trello-Eintrag gefunden';
    }
    try {
        return (new DateTimeImmutable($date))
            ->setTimezone(new DateTimeZone('Europe/Berlin'))
            ->format('d.m.Y H:i');
    } catch (Exception $exception) {
        return $date;
    }
}

function reportCardUrl(array $card): string
{
    if (!empty($card['shortLink'])) {
        return 'https://trello.com/c/' . rawurlencode((string) $card['shortLink']);
    }
    return (string) ($card['shortUrl'] ?? $card['url'] ?? '');
}

?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Bewerbungsreport – Mail Workbench</title>
    <style>
        :root { color-scheme: light dark; font-family: system-ui, sans-serif; }
        body { max-width: 90rem; margin: 3rem auto; padding: 0 1.25rem; line-height: 1.5; }
        .status { padding: 1rem; border: 1px solid color-mix(in srgb, currentColor 30%, transparent); border-radius: .5rem; }
        .warnings { color: #8a5a00; }
        .table-wrap { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; margin-top: 1.5rem; }
        th, td { padding: .7rem; border-bottom: 1px solid color-mix(in srgb, currentColor 25%, transparent); text-align: left; vertical-align: top; }
        th { white-space: nowrap; }
        .muted { color: GrayText; }
        .rejected { text-decoration: line-through; }
        .month-count { display: inline-block; margin: .25rem .5rem .25rem 0; padding: .35rem .7rem; border: 1px solid color-mix(in srgb, currentColor 25%, transparent); border-radius: .4rem; }
        .edit-entry { min-width: 18rem; }
        .edit-entry label, .manual-entry label { display: block; margin: .35rem 0; }
        input, button { font: inherit; }
        nav { margin-bottom: 1.5rem; }
    </style>
</head>
<body>
    <main>
        <nav><a href="index.php">← Zur Jobübersicht</a></nav>
        <h1>Bewerbungsreport</h1>
        <p>Nachweis der versendeten Bewerbungen, ergänzt um lokale Jobdaten. Absagen erscheinen zusätzlich in einer eigenen Übersicht.</p>
        <form method="get"><label for="from">Ab Monat</label> <input id="from" name="from" type="month" min="2026-08" value="<?= reportEscape($startMonth) ?>"> <button type="submit">Filtern</button></form>
        <?php if (isset($_GET['saved'])): ?><p class="status" role="status">Eintrag gespeichert.</p><?php endif; ?>

        <?php if ($reportError !== null): ?>
            <p class="status" role="alert"><?= reportEscape($reportError) ?></p>
        <?php endif; ?>
        <?php foreach ($reportWarnings as $warning): ?>
            <p class="status warnings" role="status"><?= reportEscape($warning) ?></p>
        <?php endforeach; ?>

        <?php if ($reportError === null): ?>
            <details class="manual-entry"><summary>Bewerbung manuell eintragen</summary>
                <form method="post"><input type="hidden" name="action" value="save_report_entry">
                    <label>Berufsbezeichnung<input name="title" maxlength="500" required></label>
                    <label>Unternehmen<input name="company" maxlength="255"></label>
                    <label>Ort<input name="location" maxlength="255"></label>
                    <label>Bewerbungsdatum<input name="applied_at" type="date" min="2026-08-01" required></label>
                    <label>Absagedatum (optional)<input name="rejection_at" type="date"></label>
                    <label>Trello-Link (optional)<input name="trello_url" type="url"></label>
                    <button type="submit">Eintrag speichern</button>
                </form>
            </details>
            <?php if ($reportRows === []): ?>
                <p>Im gewählten Zeitraum gibt es noch keine Bewerbungen.</p>
            <?php else: ?>
                <h2>Bewerbungen pro Monat</h2>
                <p><?php if ($monthlyApplications === []): ?>Keine Bewerbungsdaten vorhanden.<?php else: ?>
                    <?php ksort($monthlyApplications); foreach ($monthlyApplications as $month => $cards): if ($month < $startMonth) continue; $count = count($cards); ?>
                        <span class="month-count"><strong><?= reportEscape((new DateTimeImmutable($month . '-01'))->format('m.Y')) ?>:</strong> <?= $count ?> von mindestens 3 <?= $count >= 3 ? '✓' : '—' ?></span>
                    <?php endforeach; ?>
                <?php endif; ?></p>
                <p class="muted">Die Bewerbungsdaten stammen aus Trellos Kartenaktivität. Pro Monat zählt jede Karte aus „Bewerbung raus“ einmal. Der Anzeigen-Link führt zur neuesten Publikation; die Trello-Karte bleibt separat verlinkt.</p>
                <h2>Versendete Bewerbungen</h2>
                <div class="table-wrap">
                    <table>
                        <thead>
                            <tr>
                                <th>Bewerbung raus</th>
                                <th>Berufsbezeichnung</th>
                                <th>Unternehmen</th>
                                <th>Ort</th>
                                <th>Absage erhalten</th>
                                <th>Aktuelle Stellenanzeige</th>
                                <th>Trello-Karte</th>
                                <th>Bearbeiten</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($reportRows as $row): ?>
                                <?php
                                $card = $row['card'];
                                $cardUrl = reportCardUrl($card);
                                $applicationAction = $row['application'];
                                $rejectionAction = $row['rejection'];
                                $job = $row['job'];
                                $latestUrl = is_array($job) ? (string) ($job['latest_url'] ?? '') : '';
                                $latestUrlParts = parse_url($latestUrl);
                                $safeLatestUrl = is_array($latestUrlParts)
                                    && in_array(strtolower($latestUrlParts['scheme'] ?? ''), ['http', 'https'], true);
                                ?>
                                <tr>
                                    <td><?= reportEscape(reportDate($applicationAction)) ?></td>
                                    <td><span class="<?= $rejectionAction !== null ? 'rejected' : '' ?>"><?= reportEscape((string) (is_array($job) ? $job['title'] : ($card['name'] ?? 'Keine lokale Jobzuordnung'))) ?></span></td>
                                    <td><?= reportEscape((string) (is_array($job) ? ($job['company_name'] ?? '') : '')) ?: '—' ?></td>
                                    <td><?= reportEscape((string) (is_array($job) ? ($job['location'] ?? '') : '')) ?: '—' ?></td>
                                    <td><?= $rejectionAction !== null ? 'Ja' : 'Nein' ?></td>
                                    <td>
                                        <?php if ($safeLatestUrl): ?>
                                            <a href="<?= reportEscape($latestUrl) ?>" target="_blank" rel="noopener noreferrer">Anzeige öffnen ↗</a>
                                        <?php else: ?>
                                            <span class="muted">Kein Anzeigen-Link in der DB</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($cardUrl !== ''): ?>
                                            <a href="<?= reportEscape($cardUrl) ?>" target="_blank" rel="noopener noreferrer"><?= reportEscape((string) ($card['name'] ?? 'Karte öffnen')) ?> ↗</a>
                                        <?php else: ?>—<?php endif; ?>
                                        <?php if (!empty($card['closed'])): ?><br><span class="muted">Archiviert</span><?php endif; ?>
                                    </td>
                                    <td><details class="edit-entry"><summary>Eintrag bearbeiten</summary>
                                        <form method="post">
                                            <input type="hidden" name="action" value="save_report_entry">
                                            <input type="hidden" name="entry_id" value="<?= (int) ($row['entry']['id'] ?? 0) ?>">
                                            <input type="hidden" name="trello_card_id" value="<?= reportEscape((string) ($card['id'] ?? '')) ?>">
                                            <input type="hidden" name="trello_url" value="<?= reportEscape($cardUrl) ?>">
                                            <label>Berufsbezeichnung<input name="title" maxlength="500" required value="<?= reportEscape((string) (is_array($job) ? $job['title'] : ($card['name'] ?? ''))) ?>"></label>
                                            <label>Unternehmen<input name="company" maxlength="255" value="<?= reportEscape((string) (is_array($job) ? ($job['company_name'] ?? '') : '')) ?>"></label>
                                            <label>Ort<input name="location" maxlength="255" value="<?= reportEscape((string) (is_array($job) ? ($job['location'] ?? '') : '')) ?>"></label>
                                            <label>Bewerbungsdatum<input name="applied_at" type="date" min="2026-08-01" required value="<?= reportEscape(substr((string) ($applicationAction['date'] ?? ''), 0, 10)) ?>"></label>
                                            <label>Absagedatum<input name="rejection_at" type="date" value="<?= reportEscape(substr((string) ($rejectionAction['date'] ?? ''), 0, 10)) ?>"></label>
                                            <button type="submit">Speichern</button>
                                        </form>
                                    </details></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <h2>Absagen</h2>
                <?php $rejectedRows = array_values(array_filter($reportRows, static fn (array $row): bool => $row['rejection'] !== null)); ?>
                <?php if ($rejectedRows === []): ?><p>Noch keine Absagen erfasst.</p><?php else: ?>
                    <div class="table-wrap"><table><thead><tr><th>Absage am</th><th>Berufsbezeichnung</th><th>Unternehmen</th><th>Trello-Karte</th></tr></thead><tbody>
                        <?php foreach ($rejectedRows as $row): $job = $row['job']; $cardUrl = reportCardUrl($row['card']); ?>
                            <tr><td><?= reportEscape(reportDate($row['rejection'])) ?></td><td><?= reportEscape((string) (is_array($job) ? $job['title'] : $row['card']['name'])) ?></td><td><?= reportEscape((string) (is_array($job) ? ($job['company_name'] ?? '') : '')) ?: '—' ?></td><td><?php if ($cardUrl !== ''): ?><a href="<?= reportEscape($cardUrl) ?>" target="_blank" rel="noopener noreferrer">Karte öffnen ↗</a><?php endif; ?></td></tr>
                        <?php endforeach; ?>
                    </tbody></table></div>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>
    </main>
</body>
</html>
