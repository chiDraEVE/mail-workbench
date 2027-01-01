<?php
declare(strict_types=1);

/**
 * Small local entry point for Mail Workbench.
 *
 * Apache/PHP environment variables take precedence. The project .env file is
 * used as a fallback when it is readable by the PHP process.
 */
$localSettings = [];
$envFile = __DIR__ . '/.env';

if (is_readable($envFile)) {
    $parsedSettings = @parse_ini_file($envFile, false, INI_SCANNER_RAW);
    if (is_array($parsedSettings)) {
        $localSettings = $parsedSettings;
    }
}

$setting = static function (string $name, ?string $default = null) use ($localSettings): ?string {
    $environmentValue = getenv($name);
    if ($environmentValue !== false) {
        return $environmentValue;
    }

    $localValue = $localSettings[$name] ?? $default;
    return is_string($localValue) ? $localValue : $default;
};

$databaseHost = $setting('DB_HOST', 'localhost');
$databasePort = $setting('DB_PORT', '3306');
$databaseName = $setting('DB_NAME');
$databaseUser = $setting('DB_USER');
$databasePassword = $setting('DB_PASSWORD');
$trelloApiKey = $setting('TRELLO_API_KEY');
$trelloApiToken = $setting('TRELLO_API_TOKEN');
$trelloBoardId = $setting('TRELLO_BOARD_ID');
$trelloBoardApiId = $trelloBoardId;
$recruitingCompanies = json_decode((string) @file_get_contents(__DIR__ . '/recruiting_companies.json'), true);
$recruitingCompanies = is_array($recruitingCompanies) ? array_values(array_filter($recruitingCompanies, 'is_string')) : [];
$recruitingCompanyNamesByNormalized = [];
foreach ($recruitingCompanies as $recruitingCompany) {
    $normalizedRecruitingCompany = lowercase(trim(preg_replace('/\s+/u', ' ', $recruitingCompany) ?? $recruitingCompany));
    if ($normalizedRecruitingCompany !== '') {
        $recruitingCompanyNamesByNormalized[$normalizedRecruitingCompany] = $recruitingCompany;
    }
}

$missingSettings = [];
foreach (['DB_NAME' => $databaseName, 'DB_USER' => $databaseUser, 'DB_PASSWORD' => $databasePassword] as $name => $value) {
    if ($value === null || trim($value) === '') {
        $missingSettings[] = $name;
    }
}

$databaseConnected = false;
$pageError = null;
$actionMessage = null;
$jobs = [];
$publicationsByJob = [];
$jobsByPublicationUrl = [];
$trelloLists = [];
$trelloLabels = [];
$automaticTrelloLabelNames = [
    'abweichender stack',
    'unterqualifiziert',
    'möglich',
    'kandidat nächste bewerbung',
];
$trelloLabelHotkeys = [
    'unterqualifiziert' => 'u',
    'abweichender stack' => 'a',
    'anderer stack' => 'a',
    'remote-angabe irreführend' => 'r',
];
$trelloCardsById = [];
$trelloError = null;
$trelloMessage = null;
$titleOverrideConfirmation = null;
$trelloReady = false;
$trelloSearch = $_GET['trello_search'] ?? '';
$trelloSearch = is_string($trelloSearch) ? trim($trelloSearch) : '';
$trelloSearchResults = [];
$singleSearchCardId = '';
$totalJobs = 0;
$pageNumber = filter_input(INPUT_GET, 'page', FILTER_VALIDATE_INT);
$pageNumber = max(1, $pageNumber === false || $pageNumber === null ? 1 : $pageNumber);
$platform = $_GET['platform'] ?? '';
$platform = is_string($platform) ? $platform : '';
$period = $_GET['period'] ?? 'all';
$period = is_string($period) && in_array($period, ['all', '1', '3', '6'], true) ? $period : 'all';
$sort = $_GET['sort'] ?? 'recent';
$sort = is_string($sort) ? $sort : 'recent';
$sortOrders = [
    'recent' => 'MAX(p.last_seen_at) DESC, j.id DESC',
    'oldest' => 'MAX(p.last_seen_at) ASC, j.id ASC',
    'title' => 'j.title ASC, j.id DESC',
    'company' => 'COALESCE(c.name, \'\') ASC, j.title ASC, j.id DESC',
];
if (!array_key_exists($sort, $sortOrders)) {
    $sort = 'recent';
}
$pageSize = 50;
$pageCount = 1;

if ($missingSettings !== []) {
    http_response_code(503);
    $pageError = 'Datenbank-Einstellungen fehlen: ' . implode(', ', $missingSettings) . '.';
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
        $connection->query('SELECT 1');
        $databaseConnected = true;

        $requestedAction = $_POST['action'] ?? '';
        $isTrelloAction = in_array($requestedAction, [
            'link_trello_card', 'create_trello_card', 'manage_trello_card',
            'get_trello_card_attachments', 'merge_trello_cards',
        ], true);
        if (isAjaxRequest() && $isTrelloAction) {
            $trelloBoardApiId = trim((string) ($_POST['trello_board_api_id'] ?? ''));
            $trelloReady = $trelloBoardApiId !== ''
                && $trelloApiKey !== null && trim($trelloApiKey) !== ''
                && $trelloApiToken !== null && trim($trelloApiToken) !== '';
            if (!$trelloReady) {
                $trelloError = 'Trello-Einstellungen oder Board-Kennung fehlen.';
            } else {
                try {
                    $trelloLists = trelloRequest(
                        'GET', 'boards/' . rawurlencode($trelloBoardApiId) . '/lists',
                        $trelloApiKey, $trelloApiToken,
                        ['fields' => 'id,name,closed']
                    );
                    $trelloLabels = trelloRequest(
                        'GET', 'boards/' . rawurlencode($trelloBoardApiId) . '/labels',
                        $trelloApiKey, $trelloApiToken,
                        ['limit' => 1000, 'fields' => 'id,name,color']
                    );
                } catch (RuntimeException $exception) {
                    $trelloError = $exception->getMessage();
                    $trelloReady = false;
                }
            }
        } elseif (!isAjaxRequest()) {
        $missingTrelloSettings = [];
        foreach ([
            'TRELLO_API_KEY' => $trelloApiKey,
            'TRELLO_API_TOKEN' => $trelloApiToken,
            'TRELLO_BOARD_ID' => $trelloBoardId,
        ] as $name => $value) {
            if ($value === null || trim($value) === '') {
                $missingTrelloSettings[] = $name;
            }
        }
        if ($missingTrelloSettings !== []) {
            $trelloError = 'Trello-Einstellungen fehlen: ' . implode(', ', $missingTrelloSettings) . '.';
        } else {
            try {
                $configuredBoard = trelloRequest(
                    'GET', 'boards/' . rawurlencode($trelloBoardId),
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,name,shortLink']
                );
                $trelloBoardApiId = (string) ($configuredBoard['id'] ?? '');
                if ($trelloBoardApiId === '') {
                    throw new RuntimeException('Trello konnte die konfigurierte Board-Kennung nicht auflösen.');
                }
                $trelloLists = trelloRequest(
                    'GET', 'boards/' . rawurlencode($trelloBoardApiId) . '/lists',
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,name,closed']
                );
                $trelloLabels = trelloRequest(
                    'GET', 'boards/' . rawurlencode($trelloBoardApiId) . '/labels',
                    $trelloApiKey, $trelloApiToken,
                    ['limit' => 1000, 'fields' => 'id,name,color']
                );
                if ($trelloSearch !== '') {
                    $searchResponse = trelloRequest(
                        'GET', 'search',
                        $trelloApiKey, $trelloApiToken,
                        [
                            'query' => $trelloSearch,
                            'modelTypes' => 'cards',
                            'idBoards' => $trelloBoardApiId,
                            'cards_limit' => 1000,
                            'cards_page' => 0,
                            'card_fields' => 'id,idBoard,idList,idLabels,name,closed,url,shortUrl,shortLink',
                        ]
                    );
                    // Trello's Search endpoint returns a result object with a
                    // `cards` collection; accept a plain card list as well.
                    $trelloSearchResults = is_array($searchResponse['cards'] ?? null)
                        ? $searchResponse['cards']
                        : (array_is_list($searchResponse) ? $searchResponse : []);
                    $trelloSearchResults = array_values(array_filter(
                        $trelloSearchResults,
                        static fn ($card): bool => is_array($card)
                            && (empty($card['idBoard']) || (string) $card['idBoard'] === $trelloBoardApiId)
                    ));
                    $trelloListNamesById = [];
                    foreach ($trelloLists as $trelloList) {
                        if (!empty($trelloList['id']) && isset($trelloList['name'])) {
                            $trelloListNamesById[(string) $trelloList['id']] = (string) $trelloList['name'];
                        }
                    }
                    $trelloLabelDetailsById = [];
                    foreach ($trelloLabels as $trelloLabel) {
                        if (!empty($trelloLabel['id'])) {
                            $trelloLabelDetailsById[(string) $trelloLabel['id']] = [
                                'name' => (string) ($trelloLabel['name'] ?? ''),
                                'color' => (string) ($trelloLabel['color'] ?? ''),
                            ];
                        }
                    }
                    foreach ($trelloSearchResults as &$trelloCard) {
                        $listId = (string) ($trelloCard['idList'] ?? '');
                        if (($listId === '' || !isset($trelloCard['idLabels']) || !is_array($trelloCard['idLabels'])) && !empty($trelloCard['id'])) {
                            $cardDetails = trelloRequest(
                                'GET', 'cards/' . rawurlencode((string) $trelloCard['id']),
                                $trelloApiKey, $trelloApiToken,
                                ['fields' => 'id,idBoard,idList,idLabels']
                            );
                            if ($listId === '') {
                                $listId = (string) ($cardDetails['idList'] ?? '');
                                $trelloCard['idList'] = $listId;
                            }
                            if (!isset($trelloCard['idLabels']) || !is_array($trelloCard['idLabels'])) {
                                $trelloCard['idLabels'] = is_array($cardDetails['idLabels'] ?? null) ? $cardDetails['idLabels'] : [];
                            }
                        }
                        if ($listId === '' || !isset($trelloListNamesById[$listId])) {
                            throw new RuntimeException(
                                'Trello konnte für Karte „' . (string) ($trelloCard['name'] ?? $trelloCard['id'] ?? 'unbekannt')
                                . '“ keine passende Board-Liste zuordnen (Listen-ID: ' . ($listId !== '' ? $listId : 'fehlt') . ').'
                            );
                        }
                        $trelloCard['listName'] = $trelloListNamesById[$listId];
                        $trelloCard['labels'] = [];
                        foreach (($trelloCard['idLabels'] ?? []) as $labelId) {
                            $labelId = (string) $labelId;
                            if (isset($trelloLabelDetailsById[$labelId])) {
                                $trelloCard['labels'][] = $trelloLabelDetailsById[$labelId];
                            }
                        }
                        if (!empty($trelloCard['id'])) {
                            $trelloCardsById[(string) $trelloCard['id']] = $trelloCard;
                        }
                    }
                    unset($trelloCard);
                    usort($trelloSearchResults, static function (array $left, array $right) use ($trelloSearch): int {
                        return trelloMatchBreakdown($trelloSearch, (string) ($right['name'] ?? ''))['average']
                            <=> trelloMatchBreakdown($trelloSearch, (string) ($left['name'] ?? ''))['average'];
                    });
                }
                if (count($trelloSearchResults) === 1) {
                    $singleSearchCardId = (string) $trelloSearchResults[0]['id'];
                }
                $trelloReady = true;

            } catch (RuntimeException $exception) {
                $trelloError = $exception->getMessage();
                $trelloReady = false;
            }
        }

        }

        if (isAjaxRequest() && $requestedAction === 'merge_trello_cards') {
            try {
                if (!$trelloReady) {
                    throw new RuntimeException($trelloError ?? 'Die Trello-API ist nicht verfügbar.');
                }
                $sourceCardId = trim((string) ($_POST['source_card_id'] ?? ''));
                $targetCardId = trim((string) ($_POST['target_card_id'] ?? ''));
                if ($sourceCardId === '' || $targetCardId === '' || $sourceCardId === $targetCardId) {
                    throw new RuntimeException('Bitte ziehe eine andere Karte auf die Zielkarte.');
                }
                $sourceCard = trelloRequest(
                    'GET', 'cards/' . rawurlencode($sourceCardId),
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,idBoard,name,idLabels']
                );
                $targetCard = trelloRequest(
                    'GET', 'cards/' . rawurlencode($targetCardId),
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,idBoard,name,idLabels']
                );
                if (($sourceCard['idBoard'] ?? '') !== $trelloBoardApiId
                    || ($targetCard['idBoard'] ?? '') !== $trelloBoardApiId) {
                    throw new RuntimeException('Beide Karten müssen zum konfigurierten Job-Board gehören.');
                }
                $targetLabelIds = array_values(array_unique(array_filter(
                    array_map('strval', is_array($targetCard['idLabels'] ?? null) ? $targetCard['idLabels'] : []),
                    static fn (string $labelId): bool => $labelId !== ''
                )));
                $sourceLabelIds = array_values(array_unique(array_filter(
                    array_map('strval', is_array($sourceCard['idLabels'] ?? null) ? $sourceCard['idLabels'] : []),
                    static fn (string $labelId): bool => $labelId !== ''
                )));
                $labelsToAdd = array_values(array_diff($sourceLabelIds, $targetLabelIds));
                $sourceAttachments = trelloRequest(
                    'GET', 'cards/' . rawurlencode($sourceCardId) . '/attachments',
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,name,url,date,isUpload']
                );
                $targetAttachments = trelloRequest(
                    'GET', 'cards/' . rawurlencode($targetCardId) . '/attachments',
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,name,url,date']
                );
                $targetAttachmentUrls = [];
                foreach ($targetAttachments as $attachment) {
                    $normalizedUrl = normalizeTrelloListingUrl((string) ($attachment['url'] ?? ''));
                    if ($normalizedUrl !== '') {
                        $targetAttachmentUrls[$normalizedUrl] = true;
                    }
                }
                $attachmentsCopied = 0;
                $attachmentsSkipped = 0;
                foreach ($sourceAttachments as $attachment) {
                    if (!empty($attachment['isUpload'])) {
                        throw new RuntimeException('Die Quellkarte enthält eine hochgeladene Datei. Sie wurde nicht gelöscht, da dieser Anhang nicht sicher als Link kopiert werden kann.');
                    }
                    $attachmentUrl = trim((string) ($attachment['url'] ?? ''));
                    $normalizedUrl = normalizeTrelloListingUrl($attachmentUrl);
                    if ($attachmentUrl === '' || $normalizedUrl === '') {
                        throw new RuntimeException('Ein Anhang ohne übertragbare URL wurde gefunden. Die Quellkarte blieb erhalten.');
                    }
                    if (isset($targetAttachmentUrls[$normalizedUrl])) {
                        $attachmentsSkipped++;
                        continue;
                    }
                    $attachmentParameters = ['url' => $attachmentUrl];
                    if (!empty($attachment['name'])) {
                        $attachmentParameters['name'] = (string) $attachment['name'];
                    }
                    trelloRequest(
                        'POST', 'cards/' . rawurlencode($targetCardId) . '/attachments',
                        $trelloApiKey, $trelloApiToken,
                        $attachmentParameters
                    );
                    $targetAttachmentUrls[$normalizedUrl] = true;
                    $attachmentsCopied++;
                }
                foreach ($labelsToAdd as $labelId) {
                    trelloRequest(
                        'POST', 'cards/' . rawurlencode($targetCardId) . '/idLabels',
                        $trelloApiKey, $trelloApiToken,
                        ['value' => $labelId]
                    );
                }
                $labelsAdded = count($labelsToAdd);

                $updateMappings = $connection->prepare(
                    'UPDATE job_trello_cards
                     SET trello_card_id=:target_id
                     WHERE trello_board_id=:board_id AND trello_card_id=:source_id'
                );
                $updateMappings->execute([
                    ':target_id' => $targetCardId,
                    ':board_id' => $trelloBoardApiId,
                    ':source_id' => $sourceCardId,
                ]);
                trelloRequest(
                    'DELETE', 'cards/' . rawurlencode($sourceCardId),
                    $trelloApiKey, $trelloApiToken
                );
                sendJsonResponse([
                    'success' => true,
                    'attachments_copied' => $attachmentsCopied,
                    'attachments_skipped' => $attachmentsSkipped,
                    'labels_added' => $labelsAdded,
                    'source_name' => (string) ($sourceCard['name'] ?? ''),
                    'target_name' => (string) ($targetCard['name'] ?? ''),
                ]);
            } catch (RuntimeException $exception) {
                sendJsonResponse(['success' => false, 'message' => $exception->getMessage()], 422);
            } catch (PDOException $exception) {
                sendJsonResponse(['success' => false, 'message' => 'Die Job-Zuordnung konnte beim Zusammenführen nicht aktualisiert werden. Die Quellkarte wurde nicht gelöscht.'], 503);
            }
        }

        if (isAjaxRequest() && $requestedAction === 'get_trello_card_attachments') {
            try {
                if (!$trelloReady) {
                    throw new RuntimeException($trelloError ?? 'Die Trello-API ist nicht verfügbar.');
                }
                $cardId = trim((string) ($_POST['card_id'] ?? ''));
                if ($cardId === '') {
                    throw new RuntimeException('Die Trello-Karten-ID fehlt.');
                }
                $card = trelloRequest(
                    'GET', 'cards/' . rawurlencode($cardId),
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,idBoard']
                );
                if (($card['idBoard'] ?? '') !== $trelloBoardApiId) {
                    throw new RuntimeException('Die Karte gehört nicht zum konfigurierten Job-Board.');
                }
                $attachments = trelloRequest(
                    'GET', 'cards/' . rawurlencode($cardId) . '/attachments',
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,name,url,date']
                );
                sendJsonResponse(['success' => true, 'attachments' => $attachments]);
            } catch (RuntimeException $exception) {
                sendJsonResponse(['success' => false, 'message' => $exception->getMessage()], 422);
            }
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && $requestedAction === 'manage_trello_card') {
            try {
                if (!$trelloReady) {
                    throw new RuntimeException($trelloError ?? 'Die Trello-API ist nicht verfügbar.');
                }
                $cardId = trim((string) ($_POST['card_id'] ?? ''));
                $cardOperation = trim((string) ($_POST['card_operation'] ?? ''));
                if ($cardId === '') {
                    throw new RuntimeException('Die Trello-Karten-ID fehlt.');
                }
                $card = trelloRequest(
                    'GET', 'cards/' . rawurlencode($cardId),
                    $trelloApiKey, $trelloApiToken,
                    ['fields' => 'id,idBoard,closed,name']
                );
                if (($card['idBoard'] ?? '') !== $trelloBoardApiId) {
                    throw new RuntimeException('Die Karte gehört nicht zum konfigurierten Job-Board.');
                }
                if ($cardOperation === 'move') {
                    $targetListId = trim((string) ($_POST['target_list_id'] ?? ''));
                    $targetList = null;
                    foreach ($trelloLists as $trelloList) {
                        if ((string) ($trelloList['id'] ?? '') === $targetListId && empty($trelloList['closed'])) {
                            $targetList = $trelloList;
                            break;
                        }
                    }
                    if ($targetList === null) {
                        throw new RuntimeException('Die ausgewählte Ziel-Liste ist nicht verfügbar.');
                    }
                    trelloRequest(
                        'PUT', 'cards/' . rawurlencode($cardId),
                        $trelloApiKey, $trelloApiToken,
                        ['idList' => $targetListId, 'closed' => false]
                    );
                    $cardNotice = 'moved';
                } elseif ($cardOperation === 'archive' || $cardOperation === 'restore') {
                    trelloRequest(
                        'PUT', 'cards/' . rawurlencode($cardId),
                        $trelloApiKey, $trelloApiToken,
                        ['closed' => $cardOperation === 'archive']
                    );
                    $cardNotice = $cardOperation === 'archive' ? 'archived' : 'restored';
                } elseif ($cardOperation === 'delete') {
                    trelloRequest(
                        'DELETE', 'cards/' . rawurlencode($cardId),
                        $trelloApiKey, $trelloApiToken
                    );
                    $cardNotice = 'deleted';
                } else {
                    throw new RuntimeException('Unbekannte Trello-Aktion.');
                }
                header('Location: ?' . http_build_query([
                    'trello_search' => $trelloSearch,
                    'platform' => $platform,
                    'period' => $period,
                    'sort' => $sort,
                    'page' => $pageNumber,
                    'trello_notice' => $cardNotice,
                    'card_name' => (string) ($card['name'] ?? ''),
                ]));
                exit;
            } catch (RuntimeException $exception) {
                $trelloMessage = $exception->getMessage();
            }
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($requestedAction, ['delete_job', 'delete_jobs'], true)) {
            $jobIds = [];
            if ($requestedAction === 'delete_job') {
                $singleJobId = filter_var($_POST['job_id'] ?? null, FILTER_VALIDATE_INT);
                if ($singleJobId !== false && $singleJobId !== null && $singleJobId > 0) {
                    $jobIds[] = $singleJobId;
                }
            } else {
                $submittedJobIds = $_POST['job_ids'] ?? [];
                if (is_array($submittedJobIds)) {
                    foreach ($submittedJobIds as $submittedJobId) {
                        $validJobId = filter_var($submittedJobId, FILTER_VALIDATE_INT);
                        if ($validJobId !== false && $validJobId !== null && $validJobId > 0) {
                            $jobIds[] = $validJobId;
                        }
                    }
                }
            }
            $jobIds = array_values(array_unique($jobIds));

            if ($jobIds === []) {
                $actionMessage = 'Wähle mindestens einen gültigen Job zum Löschen aus.';
            } else {
                $placeholders = implode(', ', array_fill(0, count($jobIds), '?'));
                $deleteJobs = $connection->prepare('DELETE FROM jobs WHERE id IN (' . $placeholders . ')');
                $deleteJobs->execute($jobIds);
                $deletedCount = $deleteJobs->rowCount();
                $redirectQuery = [
                    'notice' => 'deleted',
                    'deleted' => $deletedCount,
                    'sort' => $sort,
                    'platform' => $platform,
                    'period' => $period,
                    'page' => $pageNumber,
                ];
                if (isAjaxRequest()) {
                    sendJsonResponse(['success' => true, 'deleted' => $deletedCount]);
                }
                header('Location: ?' . http_build_query($redirectQuery));
                exit;
            }
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_job') {
            $jobId = filter_input(INPUT_POST, 'job_id', FILTER_VALIDATE_INT);
            $title = trim((string) ($_POST['title'] ?? ''));
            $companyName = trim((string) ($_POST['company'] ?? ''));
            $location = trim((string) ($_POST['location'] ?? ''));
            $workMode = trim((string) ($_POST['work_mode'] ?? ''));
            $employmentType = trim((string) ($_POST['employment_type'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            if (!$jobId || $title === '') {
                throw new RuntimeException('Titel und gültige Job-ID werden benötigt.');
            }
            $connection->beginTransaction();
            $companyId = null;
            if ($companyName !== '') {
                $normalizedName = function_exists('mb_strtolower')
                    ? mb_strtolower(preg_replace('/\\s+/', ' ', $companyName))
                    : strtolower(preg_replace('/\\s+/', ' ', $companyName));
                $companyLookup = $connection->prepare('SELECT id FROM companies WHERE normalized_name=:name ORDER BY id LIMIT 1');
                $companyLookup->execute([':name' => $normalizedName]);
                $companyId = $companyLookup->fetchColumn();
                if ($companyId === false) {
                    $insertCompany = $connection->prepare('INSERT INTO companies (name, normalized_name) VALUES (:name, :normalized)');
                    $insertCompany->execute([':name' => $companyName, ':normalized' => $normalizedName]);
                    $companyId = (int) $connection->lastInsertId();
                }
            }
            $updateJob = $connection->prepare(
                'UPDATE jobs SET title=:title, employer_company_id=:company, location=:location, work_mode=:mode,
                 employment_type=:employment_type, description=:description WHERE id=:id'
            );
            $updateJob->execute([
                ':title' => $title, ':company' => $companyId,
                ':location' => $location !== '' ? $location : null,
                ':mode' => $workMode !== '' ? $workMode : null,
                ':employment_type' => $employmentType !== '' ? $employmentType : null,
                ':description' => $description !== '' ? $description : null, ':id' => $jobId,
            ]);
            $connection->commit();
            if (isAjaxRequest()) {
                sendJsonResponse(['success' => true, 'job_id' => $jobId, 'title' => $title, 'company' => $companyName, 'location' => $location, 'work_mode' => $workMode]);
            }
            $query = http_build_query(['sort' => $sort, 'platform' => $platform, 'period' => $period, 'page' => $pageNumber]);
            header('Location: ?' . $query);
            exit;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['link_trello_card', 'create_trello_card'], true)) {
            $jobId = filter_input(INPUT_POST, 'job_id', FILTER_VALIDATE_INT);
            if (!$trelloReady) {
                $trelloMessage = 'Die Trello-API ist nicht verfügbar; die Zuordnung wurde nicht gespeichert.';
            } elseif (!$jobId) {
                $trelloMessage = 'Ungültige Job-ID.';
            } else {
                $existingMappingStatement = $connection->prepare(
                    'SELECT trello_card_id FROM job_trello_cards WHERE job_id=:job_id'
                );
                $existingMappingStatement->execute([':job_id' => $jobId]);
                $existingCardId = $existingMappingStatement->fetchColumn();
                if ($existingCardId !== false) {
                    $trelloMessage = 'Dieser Job ist bereits einer Trello-Karte zugeordnet.';
                } elseif (($_POST['action'] ?? '') === 'link_trello_card') {
                    $cardReference = trim((string) ($_POST['trello_card_id'] ?? ''));
                    if (preg_match('~^https?://(?:www\.)?trello\.com/c/([A-Za-z0-9]+)/?(?:[^?#]*)?(?:[?#].*)?$~i', $cardReference, $match)) {
                        $cardReference = $match[1];
                    }
                    if ($cardReference === '') {
                        $trelloMessage = 'Bitte gib einen Trello-Kartenlink oder eine Karten-ID ein.';
                    } else {
                        try {
                            $card = $trelloCardsById[$cardReference] ?? trelloRequest(
                                'GET', 'cards/' . rawurlencode($cardReference),
                                $trelloApiKey, $trelloApiToken,
                                [
                                    'fields' => 'id,idBoard,idList,name,closed,url,shortUrl,shortLink',
                                    'attachments' => 'true',
                                    'attachment_fields' => 'name,url',
                                ]
                            );
                            if (($card['idBoard'] ?? '') !== $trelloBoardApiId) {
                                $trelloMessage = 'Die Karte gehört zu einem anderen Trello-Board (Karte: '
                                    . (string) ($card['idBoard'] ?? 'unbekannt')
                                    . ', konfiguriert: ' . $trelloBoardApiId . ').';
                            } else {
                                $jobTitleStatement = $connection->prepare(
                                    'SELECT j.title, c.name AS company_name, j.location
                                     FROM jobs AS j LEFT JOIN companies AS c ON c.id=j.employer_company_id
                                     WHERE j.id=:id'
                                );
                                $jobTitleStatement->execute([':id' => $jobId]);
                                $jobForCard = $jobTitleStatement->fetch();
                                $cardNameParts = array_filter([
                                    trim((string) ($jobForCard['title'] ?? '')),
                                    trim((string) ($jobForCard['company_name'] ?? '')),
                                    trim((string) ($jobForCard['location'] ?? '')),
                                ], static fn (string $part): bool => $part !== '');
                                $jobTitle = implode(' – ', $cardNameParts);
                                $titleDiffers = !titlesMatch($jobTitle, (string) ($card['name'] ?? ''));
                                $titleDecision = (string) ($_POST['title_decision'] ?? '');
                                if ($titleDiffers && !in_array($titleDecision, ['override', 'keep'], true)) {
                                    $titleOverrideConfirmation = [
                                        'job_id' => $jobId,
                                        'card_id' => (string) $card['id'],
                                        'card_name' => (string) ($card['name'] ?? ''),
                                        'job_title' => $jobTitle,
                                        'card_description' => (string) ($_POST['card_description'] ?? ''),
                                    ];
                                    $trelloMessage = 'Der vorgesehene Kartentitel unterscheidet sich vom aktuellen Trello-Kartentitel. Bitte wähle, ob du ihn überschreiben, beibehalten oder die Zuordnung abbrechen möchtest.';
                                } else {
                                $cardDescription = trim((string) ($_POST['card_description'] ?? ''));
                                // Linking a job means this is an active listing again.
                                $cardUpdates = ['closed' => false];
                                if ($titleDiffers && $titleDecision === 'override') {
                                    $cardUpdates['name'] = $jobTitle;
                                }
                                if ($cardDescription !== '') {
                                    $cardUpdates['desc'] = $cardDescription;
                                }
                                if ($cardUpdates !== []) {
                                    trelloRequest(
                                        'PUT', 'cards/' . rawurlencode((string) $card['id']),
                                        $trelloApiKey, $trelloApiToken,
                                        $cardUpdates
                                    );
                                }
                                $insertMapping = $connection->prepare(
                                    'INSERT INTO job_trello_cards
                                     (job_id, trello_board_id, trello_card_id, linked_via)
                                     VALUES (:job_id, :board_id, :card_id, \'manual\')'
                                );
                                $insertMapping->execute([
                                    ':job_id' => $jobId,
                                    ':board_id' => $trelloBoardApiId,
                                    ':card_id' => (string) $card['id'],
                                ]);
                                $existingAttachmentUrls = [];
                                foreach ($card['attachments'] ?? [] as $attachment) {
                                    $normalizedAttachmentUrl = normalizeTrelloListingUrl((string) ($attachment['url'] ?? ''));
                                    if ($normalizedAttachmentUrl !== '') {
                                        $existingAttachmentUrls[$normalizedAttachmentUrl] = true;
                                    }
                                }
                                $jobUrls = $connection->prepare(
                                    'SELECT url, normalized_url FROM job_publications WHERE job_id=:job_id ORDER BY id DESC LIMIT 1'
                                );
                                $jobUrls->execute([':job_id' => $jobId]);
                                $attachmentErrors = 0;
                                $publication = $jobUrls->fetch();
                                if ($publication) {
                                    $publicationUrl = (string) $publication['url'];
                                    $normalizedPublicationUrl = normalizeTrelloListingUrl(
                                        (string) ($publication['normalized_url'] ?: $publicationUrl)
                                    );
                                    if ($normalizedPublicationUrl !== '' && !isset($existingAttachmentUrls[$normalizedPublicationUrl])) {
                                        try {
                                            trelloRequest(
                                                'POST', 'cards/' . rawurlencode((string) $card['id']) . '/attachments',
                                                $trelloApiKey, $trelloApiToken,
                                                ['url' => $publicationUrl]
                                            );
                                        } catch (RuntimeException $exception) {
                                            $attachmentErrors++;
                                        }
                                    }
                                }
                                $query = http_build_query([
                                    'notice' => $attachmentErrors > 0 ? 'linked_attachment_warning' : 'linked',
                                    'card_url' => trelloCardUrl($card),
                                ]);
                                if (isAjaxRequest()) {
                                    sendJsonResponse(['success' => true, 'job_id' => $jobId, 'card_url' => trelloCardUrl($card), 'action' => 'linked', 'attachment_warning' => $attachmentErrors > 0]);
                                }
                                header('Location: ?' . $query);
                                exit;
                                }
                            }
                        } catch (RuntimeException $exception) {
                            $trelloMessage = $exception->getMessage();
                        } catch (PDOException $exception) {
                            $trelloMessage = 'Die Job-Karten-Zuordnung konnte nicht gespeichert werden.';
                        }
                    }
                } else {
                    $listId = trim((string) ($_POST['trello_list_id'] ?? ''));
                    $allowedListIds = array_column($trelloLists, 'id');
                    $selectableLabelIds = [];
                    foreach ($trelloLabels as $trelloLabel) {
                        if (!in_array(lowercase(trim((string) $trelloLabel['name'])), $automaticTrelloLabelNames, true)) {
                            $selectableLabelIds[] = (string) $trelloLabel['id'];
                        }
                    }
                    $labelIds = $_POST['trello_label_ids'] ?? [];
                    $labelIds = is_array($labelIds)
                        ? (isAjaxRequest()
                            ? array_values(array_map('strval', $labelIds))
                            : array_values(array_intersect(array_map('strval', $labelIds), $selectableLabelIds)))
                        : [];
                    if (!isAjaxRequest() && !in_array($listId, array_map('strval', $allowedListIds), true)) {
                        $trelloMessage = 'Bitte wähle eine gültige offene Trello-Liste.';
                    } else {
                        try {
                            $listNameById = [];
                            foreach ($trelloLists as $trelloList) {
                                if (!empty($trelloList['id']) && isset($trelloList['name'])) {
                                    $listNameById[(string) $trelloList['id']] = lowercase(trim((string) $trelloList['name']));
                                }
                            }
                            $selectedListName = $listNameById[$listId] ?? null;
                            if ($selectedListName === null) {
                                throw new RuntimeException('Die ausgewählte Trello-Liste wurde auf dem Board nicht gefunden.');
                            }
                            $labelNameForList = [
                                'abweichender stack' => 'abweichender stack',
                                'unterqualifiziert' => 'unterqualifiziert',
                            ][$selectedListName] ?? null;
                            if ($labelNameForList !== null) {
                                $matchingLabelId = null;
                                foreach ($trelloLabels as $trelloLabel) {
                                    if (lowercase(trim((string) ($trelloLabel['name'] ?? ''))) === $labelNameForList) {
                                        $matchingLabelId = (string) ($trelloLabel['id'] ?? '');
                                        break;
                                    }
                                }
                                if ($matchingLabelId === null || $matchingLabelId === '') {
                                    throw new RuntimeException('Das Trello-Label „' . $labelNameForList . '“ wurde auf dem Board nicht gefunden.');
                                }
                                $labelIds[] = $matchingLabelId;
                                $labelIds = array_values(array_unique($labelIds));
                            }
                            $jobStatement = $connection->prepare(
                                'SELECT j.title, c.name AS company_name, j.location
                                 FROM jobs AS j
                                 LEFT JOIN companies AS c ON c.id=j.employer_company_id
                                 WHERE j.id=:id'
                            );
                            $jobStatement->execute([':id' => $jobId]);
                            $jobForCard = $jobStatement->fetch();
                            if (!$jobForCard) {
                                throw new RuntimeException('Job nicht gefunden.');
                            }
                            $cardNameParts = array_filter([
                                trim((string) $jobForCard['title']),
                                trim((string) ($jobForCard['company_name'] ?? '')),
                                trim((string) ($jobForCard['location'] ?? '')),
                            ], static fn (string $part): bool => $part !== '');
                            $card = trelloRequest(
                                'POST', 'cards', $trelloApiKey, $trelloApiToken,
                                [
                                    'idList' => $listId,
                                    'name' => implode(' – ', $cardNameParts),
                                    'desc' => trim((string) ($_POST['card_description'] ?? '')),
                                    'idLabels' => $labelIds,
                                ]
                            );
                            $cardId = (string) ($card['id'] ?? '');
                            if ($cardId === '') {
                                throw new RuntimeException('Trello hat keine Karten-ID zurückgegeben.');
                            }
                            $insertMapping = $connection->prepare(
                                'INSERT INTO job_trello_cards
                                 (job_id, trello_board_id, trello_card_id, linked_via)
                                 VALUES (:job_id, :board_id, :card_id, \'created\')'
                            );
                            $insertMapping->execute([
                                ':job_id' => $jobId,
                                ':board_id' => $trelloBoardApiId,
                                ':card_id' => $cardId,
                            ]);

                            $urlStatement = $connection->prepare(
                                'SELECT url FROM job_publications WHERE job_id=:job_id ORDER BY id DESC LIMIT 1'
                            );
                            $urlStatement->execute([':job_id' => $jobId]);
                            $attachmentErrors = 0;
                            foreach ($urlStatement->fetchAll(PDO::FETCH_COLUMN) as $publicationUrl) {
                                try {
                                    trelloRequest(
                                        'POST', 'cards/' . rawurlencode($cardId) . '/attachments',
                                        $trelloApiKey, $trelloApiToken,
                                        ['url' => $publicationUrl]
                                    );
                                } catch (RuntimeException $exception) {
                                    $attachmentErrors++;
                                }
                            }
                            $notice = $attachmentErrors > 0 ? 'created_attachment_warning' : 'created';
                            if (isAjaxRequest()) {
                                sendJsonResponse(['success' => true, 'job_id' => $jobId, 'card_url' => trelloCardUrl($card), 'action' => 'created', 'attachment_warning' => $attachmentErrors > 0]);
                            }
                            header('Location: ?' . http_build_query([
                                'notice' => $notice,
                                'card_url' => trelloCardUrl($card),
                            ]));
                            exit;
                        } catch (RuntimeException $exception) {
                            $trelloMessage = $exception->getMessage();
                        } catch (PDOException $exception) {
                            $trelloMessage = 'Die Karte wurde möglicherweise erstellt, die Zuordnung konnte aber nicht gespeichert werden. Prüfe Trello, bevor du es erneut versuchst.';
                        }
                    }
                }
            }
        }

        if (isAjaxRequest() && in_array($requestedAction, ['delete_job', 'delete_jobs', 'save_job', 'link_trello_card', 'create_trello_card'], true)) {
            sendJsonResponse([
                'success' => false,
                'message' => $actionMessage ?? $trelloMessage ?? 'Die Aktion konnte nicht abgeschlossen werden.',
                'confirm_title_override' => $titleOverrideConfirmation,
            ], $titleOverrideConfirmation !== null ? 409 : 422);
        }

        $availablePlatforms = $connection->query('SELECT DISTINCT platform FROM job_publications ORDER BY platform')->fetchAll(PDO::FETCH_COLUMN);
        $where = ['NOT EXISTS (SELECT 1 FROM job_trello_cards jtc WHERE jtc.job_id=j.id)'];
        $filterParameters = [];
        if ($platform !== '') {
            $where[] = 'EXISTS (SELECT 1 FROM job_publications fp WHERE fp.job_id=j.id AND fp.platform=:platform)';
            $filterParameters[':platform'] = $platform;
        }
        if ($period !== 'all') {
            $where[] = 'EXISTS (SELECT 1 FROM job_publications fp JOIN email_observations fo ON fo.publication_id=fp.id JOIN email_messages fm ON fm.id=fo.email_id WHERE fp.job_id=j.id AND fm.received_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL ' . (int) $period . ' MONTH))';
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $countStatement = $connection->prepare('SELECT COUNT(*) FROM jobs AS j' . $whereSql);
        $countStatement->execute($filterParameters);
        $totalJobs = (int) $countStatement->fetchColumn();
        $pageCount = max(1, (int) ceil($totalJobs / $pageSize));
        $pageNumber = min($pageNumber, $pageCount);
        $offset = ($pageNumber - 1) * $pageSize;

        $jobsSql = <<<'SQL'
        SELECT j.id, j.title, c.name AS company_name, j.location, j.work_mode, j.employment_type, j.description,
               MIN(p.first_seen_at) AS first_seen_at,
               MAX(p.last_seen_at) AS last_seen_at,
               COUNT(DISTINCT p.id) AS publication_count
        FROM jobs AS j
        LEFT JOIN companies AS c ON c.id=j.employer_company_id
        LEFT JOIN job_publications AS p ON p.job_id=j.id
        __WHERE__
        GROUP BY j.id, j.title, c.name, j.location, j.work_mode, j.employment_type, j.description
        ORDER BY __ORDER_BY__
        LIMIT :limit OFFSET :offset
        SQL;
        $jobsSql = str_replace(['__ORDER_BY__', '__WHERE__'], [$sortOrders[$sort], $whereSql], $jobsSql);
        $jobsStatement = $connection->prepare($jobsSql);
        foreach ($filterParameters as $name => $value) {
            $jobsStatement->bindValue($name, $value);
        }
        $jobsStatement->bindValue(':limit', $pageSize, PDO::PARAM_INT);
        $jobsStatement->bindValue(':offset', $offset, PDO::PARAM_INT);
        $jobsStatement->execute();
        $jobs = $jobsStatement->fetchAll();

        if ($jobs !== []) {
            $jobParameters = [];
            $placeholders = [];
            foreach ($jobs as $index => $job) {
                $placeholder = ':job' . $index;
                $placeholders[] = $placeholder;
                $jobParameters[$placeholder] = (int) $job['id'];
            }

            $publicationStatement = $connection->prepare(
                'SELECT p.job_id, p.platform, p.external_id, p.url, p.last_seen_at,
                        (SELECT COUNT(*) FROM email_observations AS o
                         WHERE o.publication_id=p.id) AS email_count,
                        (SELECT m.subject FROM email_observations AS o
                         JOIN email_messages AS m ON m.id=o.email_id
                         WHERE o.publication_id=p.id
                         ORDER BY m.received_at DESC, m.id DESC LIMIT 1) AS latest_email_subject,
                        (SELECT m.received_at FROM email_observations AS o
                         JOIN email_messages AS m ON m.id=o.email_id
                         WHERE o.publication_id=p.id
                         ORDER BY m.received_at DESC, m.id DESC LIMIT 1) AS latest_email_date
                 FROM job_publications AS p
                 WHERE p.job_id IN (' . implode(', ', $placeholders) . ')
                 ORDER BY p.job_id, p.last_seen_at DESC'
            );
            $publicationStatement->execute($jobParameters);
            foreach ($publicationStatement->fetchAll() as $publication) {
                $publicationsByJob[(int) $publication['job_id']][] = $publication;
            }
        }

    } catch (PDOException $exception) {
        if (isAjaxRequest()) {
            error_log('Mail Workbench AJAX database action failed: ' . $exception->getMessage());
            sendJsonResponse(['success' => false, 'message' => 'Datenbankfehler; die Aktion wurde nicht abgeschlossen.'], 503);
        }
        http_response_code(503);
        error_log('Mail Workbench database connection failed: ' . $exception->getMessage());
        $pageError = $databaseConnected
            ? 'Die Job-Übersicht konnte nicht geladen werden. Prüfe das PHP- oder Apache-Fehlerprotokoll.'
            : 'Keine Datenbankverbindung. Prüfe das PHP- oder Apache-Fehlerprotokoll.';
        $databaseConnected = false;
    }
}

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function isAjaxRequest(): bool
{
    return strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
}

function sendJsonResponse(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function lowercase(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
}

function titlesMatch(string $left, string $right): bool
{
    $normalize = static fn (string $title): string => lowercase(trim(preg_replace('/\s+/u', ' ', $title) ?? $title));
    return $normalize($left) === $normalize($right);
}

function trelloCardUrl(array $card): string
{
    if (!empty($card['shortLink'])) {
        return 'https://trello.com/c/' . rawurlencode((string) $card['shortLink']);
    }
    return (string) ($card['shortUrl'] ?? $card['url'] ?? '');
}

function trelloMatchBreakdown(string $query, string $cardName): array
{
    $normalize = static function (string $text): string {
        $text = lowercase($text);
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text);
    };
    $normalizedQuery = $normalize($query);
    $normalizedCardName = $normalize($cardName);
    $queryWords = array_values(array_filter(preg_split('/\s+/u', $normalizedQuery) ?: []));
    $cardWords = array_values(array_filter(preg_split('/\s+/u', $normalizedCardName) ?: []));
    $queryWordCounts = array_count_values($queryWords);
    $cardWordCounts = array_count_values($cardWords);
    $sharedWordCount = 0;
    $missingWordCount = 0;
    $additionalWordCount = 0;
    foreach (array_unique(array_merge(array_keys($queryWordCounts), array_keys($cardWordCounts))) as $word) {
        $queryCount = $queryWordCounts[$word] ?? 0;
        $cardCount = $cardWordCounts[$word] ?? 0;
        $sharedWordCount += min($queryCount, $cardCount);
        $missingWordCount += max(0, $queryCount - $cardCount);
        $additionalWordCount += max(0, $cardCount - $queryCount);
    }
    $wordSimilarity = $queryWords === []
        ? 0
        : (int) round(($sharedWordCount / count($queryWords)) * 100);

    $letterCounts = static function (string $text): array {
        $letters = preg_split('//u', preg_replace('/[^\p{L}\p{N}]/u', '', $text) ?? $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_count_values($letters);
    };
    $queryLetterCounts = $letterCounts($normalizedQuery);
    $cardLetterCounts = $letterCounts($normalizedCardName);
    $queryLetterCount = array_sum($queryLetterCounts);
    $cardLetterCount = array_sum($cardLetterCounts);
    $characterDifference = 0;
    foreach (array_unique(array_merge(array_keys($queryLetterCounts), array_keys($cardLetterCounts))) as $letter) {
        $characterDifference += abs(($queryLetterCounts[$letter] ?? 0) - ($cardLetterCounts[$letter] ?? 0));
    }
    $longerCharacterCount = max($queryLetterCount, $cardLetterCount);
    $characterSimilarity = $longerCharacterCount === 0
        ? 0
        : max(0, 100 - (int) round(($characterDifference / $longerCharacterCount) * 100));

    $differentWordCount = $missingWordCount + $additionalWordCount;
    $totalWordCount = count($queryWords) + count($cardWords);
    $wordDeviation = $totalWordCount === 0
        ? 0
        : min(100, (int) round(($differentWordCount / $totalWordCount) * 100));
    $adjustedWordSimilarity = (int) round($wordSimilarity * (1 - ($wordDeviation / 100)));
    $deviationMatch = 100 - $wordDeviation;

    return [
        'average' => (int) round(($adjustedWordSimilarity + $characterSimilarity + $deviationMatch) / 3),
        'words' => $wordSimilarity,
        'adjusted_words' => $adjustedWordSimilarity,
        'characters' => $characterSimilarity,
        'deviation' => $wordDeviation,
    ];
}

function trelloLabelColorDetails(string $color): array
{
    $colors = [
        'green' => ['Grün', '#61bd4f'],
        'yellow' => ['Gelb', '#f2d600'],
        'orange' => ['Orange', '#ff9f1a'],
        'red' => ['Rot', '#eb5a46'],
        'purple' => ['Lila', '#c377e0'],
        'blue' => ['Blau', '#0079bf'],
        'sky' => ['Himmelblau', '#00c2e0'],
        'lime' => ['Limette', '#51e898'],
        'pink' => ['Pink', '#ff78cb'],
        'black' => ['Schwarz', '#344563'],
    ];
    return $colors[strtolower($color)] ?? ['Grau', '#b3bac5'];
}

function trelloListAccent(string $listName, array $labels): ?array
{
    $normalizedListName = lowercase(trim($listName));
    if ($normalizedListName === 'nicht mehr vorhanden') {
        return null;
    }
    if (in_array($normalizedListName, ['absage', 'absagen'], true)) {
        return ['class' => 'warning', 'title' => 'Liste: ' . $listName, 'color' => ''];
    }

    $labelName = match (true) {
        $normalizedListName === 'unterqualifiziert' => 'unterqualifiziert',
        $normalizedListName === 'abweichender stack' => 'abweichender stack',
        str_contains($normalizedListName, 'stellenanzeige entspricht') => 'möglich',
        str_contains($normalizedListName, 'bewerbung raus') => 'bewerbung raus',
        str_contains($normalizedListName, 'uninteressant/suspekt/absurd') => 'absurd',
        str_contains($normalizedListName, 'kandidat') && (str_contains($normalizedListName, '5') || str_contains($normalizedListName, 'näch')) => 'kandidat nächste bewerbung',
        default => null,
    };
    if ($labelName === null) {
        return null;
    }
    foreach ($labels as $label) {
        if (lowercase(trim((string) ($label['name'] ?? ''))) === $labelName) {
            [, $hex] = trelloLabelColorDetails((string) ($label['color'] ?? ''));
            return ['class' => 'label', 'title' => 'Liste: ' . $listName, 'color' => $hex];
        }
    }
    return null;
}

function trelloMatchClass(int $percent): string
{
    return $percent >= 80 ? 'high' : ($percent >= 50 ? 'medium' : 'low');
}

function trelloCardBoardName(array $card, string $configuredBoardId, array $configuredBoard): string
{
    if (!empty($card['board']['name'])) {
        return (string) $card['board']['name'];
    }
    if (empty($card['idBoard']) || ($card['idBoard'] ?? '') === $configuredBoardId) {
        return (string) ($configuredBoard['name'] ?? 'konfiguriertes Job-Board');
    }
    return (string) ($card['idBoard'] ?? 'unbekannt');
}

function trelloRequest(
    string $method,
    string $path,
    string $apiKey,
    string $apiToken,
    array $parameters = []
): array
{
    $queryParameters = ['key' => $apiKey, 'token' => $apiToken];
    $body = null;
    $headers = "Accept: application/json\r\n";
    if (strtoupper($method) === 'GET') {
        $queryParameters = array_merge($queryParameters, $parameters);
    } else {
        $body = json_encode($parameters, JSON_THROW_ON_ERROR);
        $headers .= "Content-Type: application/json\r\n";
    }
    $query = http_build_query($queryParameters);
    $context = stream_context_create([
        'http' => [
            'method' => strtoupper($method),
            'header' => $headers,
            'content' => $body ?? '',
            'timeout' => 15,
            'ignore_errors' => true,
        ],
    ]);
    $responseBody = @file_get_contents('https://api.trello.com/1/' . ltrim($path, '/') . '?' . $query, false, $context);
    $statusLine = $http_response_header[0] ?? '';
    if (!preg_match('/\s(\d{3})\s/', $statusLine, $match)) {
        throw new RuntimeException('Keine HTTP-Antwort von Trello erhalten.');
    }
    $status = (int) $match[1];
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('Trello antwortete mit HTTP ' . $status . '.');
    }
    $data = json_decode((string) $responseBody, true);
    if (strtoupper($method) === 'DELETE' && !is_array($data)) {
        return [];
    }
    if (!is_array($data)) {
        throw new RuntimeException('Trello lieferte keine gültige JSON-Antwort.');
    }
    return $data;
}

function normalizeTrelloListingUrl(string $url): string
{
    $parts = parse_url(trim($url));
    if (!is_array($parts) || empty($parts['host'])) {
        return '';
    }
    $scheme = strtolower($parts['scheme'] ?? 'https');
    $host = strtolower($parts['host']);
    $port = $parts['port'] ?? null;
    if ($port !== null && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
        $host .= ':' . $port;
    }
    $path = $parts['path'] ?? '/';
    $query = [];
    parse_str($parts['query'] ?? '', $query);
    $bareHost = preg_replace('/^www\./i', '', $host) ?? $host;
    if (($bareHost === 'linkedin.com' || str_ends_with($bareHost, '.linkedin.com'))
        && preg_match('~/(?:comm/)?jobs/view/[^/]+/?$~', $path)) {
        $path = preg_replace('~^/comm(?=/jobs/view/)~i', '', $path) ?? $path;
        $path = rtrim($path, '/') . '/';
        $query = [];
    }
    foreach (array_keys($query) as $key) {
        if (str_starts_with(strtolower((string) $key), 'utm_')
            || in_array(strtolower((string) $key), ['gclid', 'dclid', 'fbclid', 'msclkid', 'twclid', 'yclid', 'mc_cid', 'mc_eid', 'ref', 'referrer'], true)) {
            unset($query[$key]);
        }
    }
    ksort($query, SORT_NATURAL | SORT_FLAG_CASE);
    return $scheme . '://' . $host . $path . ($query ? '?' . http_build_query($query) : '');
}

?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Mail Workbench</title>
    <style>
        :root { color-scheme: light dark; font-family: system-ui, sans-serif; }
        body { max-width: 70rem; margin: 3rem auto; padding: 0 1.25rem; line-height: 1.55; }
        .status, .job { padding: 1rem; border: 1px solid color-mix(in srgb, currentColor 30%, transparent); border-radius: .5rem; }
        .success { color: #176b2c; border-color: #2b8a3e; background: #e8f5e9; }
        .job { margin: 1rem 0; }
        .job h2 { margin: 0 0 .4rem; font-size: 1.2rem; }
        .job-meta, .publication-meta { color: GrayText; }
        .recruiting-company-overview { padding: .7rem .85rem; border: 1px solid #d6a900; border-radius: .45rem; color: #5d4700; background: #fff5c2; }
        .recruiting-company-tag { display: inline-block; margin-left: .4rem; padding: 0 .4rem; border: 1px solid #d6a900; border-radius: 999px; color: #5d4700; background: #fff0a3; font-size: .78rem; font-weight: 700; vertical-align: .08em; }
        .publication { margin-top: .75rem; }
        .publication-meta { font-size: .9rem; }
        nav, .pagination { display: flex; flex-wrap: wrap; gap: 1rem; margin-top: 1.5rem; }
        .sort-form { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem; }
        .edit-form { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: .65rem; margin-top: 1rem; }
        .edit-form label { display: grid; gap: .2rem; }
        input, select, button { font: inherit; padding: .35rem; }
        .pagination { justify-content: space-between; }
        .trello-assign { margin: .75rem 0; padding: .75rem; border: 1px solid color-mix(in srgb, currentColor 20%, transparent); border-radius: .4rem; }
        .trello-labels { display: flex; flex-wrap: wrap; gap: .5rem 1rem; margin: .5rem 0; }
        .trello-match { display: inline-block; margin-left: .5rem; padding: .05rem .45rem; border-radius: 999px; font-size: .82em; font-weight: 650; }
        .trello-match.high { color: #155724; background: #d4edda; }
        .trello-match.medium { color: #765900; background: #fff3cd; }
        .trello-match.low { color: #842029; background: #f8d7da; }
        .trello-results-wide { position: relative; left: 50%; width: min(96vw, 110rem); transform: translateX(-50%); }
        .trello-card-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 30rem), 1fr)); gap: 1rem; }
        .trello-result-card { min-width: 0; padding: 1rem; border: 1px solid color-mix(in srgb, currentColor 28%, transparent); border-radius: .65rem; }
        .trello-list-accent { display: block; height: .55rem; margin: -1rem -1rem .5rem; border-radius: .65rem .65rem 0 0; }
        .trello-list-accent.warning { position: relative; height: .7rem; background: repeating-linear-gradient(45deg, #171717 0 8px, #fff 8px 16px); }
        .trello-list-accent.warning::after { position: absolute; top: 50%; left: 50%; width: .82rem; height: .82rem; border: 2px solid #fff; border-radius: 50%; background: #f01828; box-shadow: 0 0 .45rem #f01828; content: ""; transform: translate(-50%, -50%); }
        .trello-label-stripes { display: flex; height: .55rem; gap: .12rem; margin: -1rem -1rem .75rem; overflow: hidden; border-radius: .65rem .65rem 0 0; }
        .trello-label-stripes.has-list-accent { margin: 0 -1rem .75rem; border-radius: 0; }
        .trello-label-stripe { flex: 1 1 0; min-width: .4rem; }
        .trello-result-card.is-dragging { opacity: .5; }
        .trello-result-card.is-drop-target { outline: 3px solid #2b8a3e; outline-offset: 2px; }
        .trello-result-heading { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: .5rem 1rem; }
        .trello-drag-handle { display: inline-flex; align-items: center; gap: .35rem; padding: .2rem .5rem; border: 1px dashed color-mix(in srgb, currentColor 45%, transparent); border-radius: .35rem; cursor: grab; user-select: none; }
        .trello-drag-handle:active { cursor: grabbing; }
        .trello-similarity-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .5rem; margin: .85rem 0; }
        .trello-similarity-cell { padding: .6rem; border-radius: .45rem; background: color-mix(in srgb, currentColor 7%, transparent); }
        .trello-similarity-cell span, .trello-similarity-cell strong { display: block; }
        .trello-similarity-cell span { font-size: .82rem; color: GrayText; }
        .trello-similarity-cell strong { font-size: 1.15rem; }
        .trello-similarity-cell.average { background: #e8f2ff; border: 2px solid #3976b9; }
        .trello-similarity-cell.average strong { font-size: 1.35rem; font-weight: 800; }
        .trello-metric-score { display: inline-block !important; width: fit-content; padding: 0 .35rem; border-radius: .3rem; }
        .trello-metric-score.high { color: #155724; background: #d4edda; }
        .trello-metric-score.medium { color: #765900; background: #fff3cd; }
        .trello-metric-score.low { color: #842029; background: #f8d7da; }
        .title-decision-dialog { max-width: 34rem; padding: 1.25rem; border: 1px solid color-mix(in srgb, currentColor 28%, transparent); border-radius: .65rem; color: CanvasText; background: Canvas; }
        .title-decision-dialog::backdrop { background: rgb(0 0 0 / 55%); }
        .title-decision-actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: .6rem; margin-top: 1rem; }
        .trello-card-controls { display: flex; flex-wrap: wrap; align-items: end; gap: .55rem; margin-top: .8rem; }
        .trello-card-controls label { display: grid; gap: .15rem; }
        .trello-attachments { margin-top: .75rem; }
        .trello-attachment-list { overflow-wrap: anywhere; }
        @media (max-width: 42rem) { .trello-similarity-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
    </style>
</head>
<body>
    <main>
        <h1>Mail Workbench</h1>
        <?php if ($jobs !== []): ?>
            <p><a href="#first-job">Zum ersten Job ↓</a></p>
        <?php endif; ?>
        <?php if (!$databaseConnected): ?>
            <p class="status" role="status"><?= escape($pageError ?? 'Datenbankverbindung nicht verfügbar.') ?></p>
        <?php endif; ?>

        <nav aria-label="Projektdokumentation">
            <a href="report.php">Bewerbungsreport</a>
            <a href="README.de.md">README (Deutsch)</a>
            <a href="README.md">README (English)</a>
            <a href="docs/database.de.md">Datenbank einrichten</a>
            <a href="docs/database.md">Database setup</a>
            <a href="docs/trello-integration.de.md">Trello-Anleitung</a>
        </nav>

        <?php if ($databaseConnected): ?>
            <section aria-labelledby="jobs-heading">
                <h2 id="jobs-heading">Jobs ohne Trello-Zuordnung</h2>
                <p id="unassigned-job-count" data-count="<?= $totalJobs ?>"><?= number_format($totalJobs, 0, ',', '.') ?> nicht zugeordnete Jobs</p>
                <?php if ($recruitingCompanies !== []): ?>
                    <p class="recruiting-company-overview"><strong>Recruiting-Firmen mit eigener Deduplizierung:</strong>
                        <?php foreach ($recruitingCompanies as $recruitingCompanyIndex => $recruitingCompany): ?>
                            <?= $recruitingCompanyIndex > 0 ? ' · ' : '' ?><span><?= escape($recruitingCompany) ?></span>
                        <?php endforeach; ?>
                    </p>
                <?php endif; ?>
                <p class="publication-meta">Tastatur für den obersten sichtbaren Job: <kbd>d</kbd> löschen · <kbd>n</kbd> Karte in „Nicht mehr vorhanden“ erstellen · <kbd>a</kbd> Karte in „Abweichender Stack“ erstellen · <kbd>u</kbd> Karte in „Unterqualifiziert“ erstellen · <kbd>r</kbd> Label „Remote-Angabe irreführend“ setzen und in „Uninteressant“ erstellen · <kbd>ü</kbd> Karte in „Uninteressant/Suspekt/Absurd“ erstellen · <kbd>t</kbd> neue Karte vorbereiten. Kürzel wirken außerhalb von Textfeldern; im Beschreibungsfeld wechselt <kbd>Escape</kbd> zum Erstellen-Button.</p>
                <p id="ajax-status" class="status" role="status" hidden></p>
                <?php if ($actionMessage !== null): ?>
                    <p class="status" role="status"><?= escape($actionMessage) ?></p>
                <?php endif; ?>
                <?php if (($_GET['notice'] ?? '') === 'deleted'): ?>
                    <p class="status" role="status"><?= (int) ($_GET['deleted'] ?? 0) ?> Job(s) aus der Datenbank gelöscht.</p>
                <?php endif; ?>
                <?php if ($trelloError !== null): ?>
                    <p class="status" role="status">Trello-Abgleich nicht verfügbar: <?= escape($trelloError) ?>. Die Zuordnungsliste kann dadurch unvollständig sein; neue Karten und Verknüpfungen sind deaktiviert.</p>
                <?php endif; ?>
                <?php if ($trelloMessage !== null): ?>
                    <p class="status" role="status"><?= escape($trelloMessage) ?></p>
                <?php endif; ?>
                <?php
                $cardNoticeText = [
                    'moved' => 'Trello-Karte wurde in die ausgewählte Liste verschoben.',
                    'archived' => 'Trello-Karte wurde archiviert.',
                    'restored' => 'Trello-Karte wurde wiederhergestellt.',
                    'deleted' => 'Trello-Karte wurde endgültig gelöscht.',
                ][(string) ($_GET['trello_notice'] ?? '')] ?? null;
                ?>
                <?php if ($cardNoticeText !== null): ?>
                    <p class="status" role="status"><?= escape($cardNoticeText) ?><?php if (!empty($_GET['card_name']) && is_string($_GET['card_name'])): ?> <strong><?= escape($_GET['card_name']) ?></strong><?php endif; ?></p>
                <?php endif; ?>
                <?php if ($titleOverrideConfirmation !== null): ?>
                    <form method="post" class="status">
                        <input type="hidden" name="action" value="link_trello_card">
                        <input type="hidden" name="job_id" value="<?= (int) $titleOverrideConfirmation['job_id'] ?>">
                        <input type="hidden" name="trello_board_api_id" value="<?= escape($trelloBoardApiId) ?>">
                        <input type="hidden" name="trello_card_id" value="<?= escape($titleOverrideConfirmation['card_id']) ?>">
                        <input type="hidden" name="card_description" value="<?= escape($titleOverrideConfirmation['card_description']) ?>">
                        <p>Aktueller Kartentitel: <strong><?= escape($titleOverrideConfirmation['card_name']) ?></strong><br>Vorgesehener Kartentitel: <strong><?= escape($titleOverrideConfirmation['job_title']) ?></strong></p>
                        <button type="submit" name="title_decision" value="override">Kartentitel überschreiben und zuordnen</button>
                        <button type="submit" name="title_decision" value="keep">Vorhandenen Kartentitel beibehalten und zuordnen</button>
                        <a href="<?= escape((string) ($_SERVER['REQUEST_URI'] ?? '/')) ?>">Abbrechen</a>
                    </form>
                <?php endif; ?>
                <?php if (($_GET['notice'] ?? '') === 'linked'): ?>
                    <p class="status" role="status">Job wurde einer vorhandenen Trello-Karte zugeordnet.
                        <?php if (!empty($_GET['card_url']) && is_string($_GET['card_url'])): ?>
                            <a href="<?= escape($_GET['card_url']) ?>" target="_blank" rel="noopener noreferrer">Karte in Trello öffnen ↗</a>
                        <?php endif; ?>
                    </p>
                <?php elseif (($_GET['notice'] ?? '') === 'linked_attachment_warning'): ?>
                    <p class="status" role="status">Job wurde der Trello-Karte zugeordnet, aber mindestens ein fehlender Anzeigen-Link konnte nicht angehängt werden.
                        <?php if (!empty($_GET['card_url']) && is_string($_GET['card_url'])): ?>
                            <a href="<?= escape($_GET['card_url']) ?>" target="_blank" rel="noopener noreferrer">Karte in Trello öffnen ↗</a>
                        <?php endif; ?>
                    </p>
                <?php elseif (($_GET['notice'] ?? '') === 'created'): ?>
                    <p class="status" role="status">Trello-Karte wurde erstellt und dem Job zugeordnet.
                        <?php if (!empty($_GET['card_url']) && is_string($_GET['card_url'])): ?>
                            <a href="<?= escape($_GET['card_url']) ?>" target="_blank" rel="noopener noreferrer">Karte in Trello öffnen ↗</a>
                        <?php endif; ?>
                    </p>
                <?php elseif (($_GET['notice'] ?? '') === 'created_attachment_warning'): ?>
                    <p class="status" role="status">Trello-Karte wurde erstellt und zugeordnet, aber mindestens ein Anzeigen-Link konnte nicht als Anhang hinzugefügt werden.
                        <?php if (!empty($_GET['card_url']) && is_string($_GET['card_url'])): ?>
                            <a href="<?= escape($_GET['card_url']) ?>" target="_blank" rel="noopener noreferrer">Karte in Trello öffnen ↗</a>
                        <?php endif; ?>
                    </p>
                <?php endif; ?>
                <form id="trello-search-form" class="sort-form" method="get"<?= $trelloSearch !== '' && $trelloReady ? ' data-trello-focus="' . ($trelloSearchResults === [] ? 'create' : 'assign') . '"' : '' ?>>
                    <label for="trello-search">Trello-Karten durchsuchen</label>
                    <input id="trello-search" name="trello_search" type="search" value="<?= escape($trelloSearch) ?>" placeholder="Suchtext eingeben">
                    <input type="hidden" name="platform" value="<?= escape($platform) ?>">
                    <input type="hidden" name="period" value="<?= escape($period) ?>">
                    <input type="hidden" name="sort" value="<?= escape($sort) ?>">
                    <input type="hidden" name="page" value="<?= $pageNumber ?>">
                    <button type="submit" <?= !$trelloReady ? 'disabled' : '' ?>>Suchen</button>
                </form>
                <?php if ($trelloSearch !== '' && $trelloReady): ?>
                    <?php if ($trelloSearchResults === []): ?>
                        <p class="status success" role="status">Keine Einträge</p>
                    <?php else: ?>
                        <p class="status" role="status"><?= count($trelloSearchResults) ?> Treffer für „<?= escape($trelloSearch) ?>“.</p>
                        <p class="publication-meta">Zusammenführen: Ziehe eine Quellkarte auf eine Zielkarte. Einmalige Anhänge werden übertragen und Labels ergänzt; danach wird die Quellkarte gelöscht. Beschreibung und Liste der Zielkarte bleiben erhalten.</p>
                        <div class="trello-results-wide">
                            <div class="trello-card-grid">
                            <?php foreach ($trelloSearchResults as $matchedCard): ?>
                                <?php $matchedCardUrl = trelloCardUrl($matchedCard); ?>
                                <?php $match = trelloMatchBreakdown($trelloSearch, (string) ($matchedCard['name'] ?? '')); ?>
                                <?php $listAccent = trelloListAccent((string) ($matchedCard['listName'] ?? ''), $trelloLabels); ?>
                                <article class="trello-result-card" data-trello-card-id="<?= escape((string) ($matchedCard['id'] ?? '')) ?>" data-board-id="<?= escape($trelloBoardApiId) ?>">
                                    <?php if ($listAccent !== null): ?>
                                        <span class="trello-list-accent <?= escape($listAccent['class']) ?>"<?= $listAccent['class'] === 'label' ? ' style="background-color: ' . escape($listAccent['color']) . '"' : '' ?> title="<?= escape($listAccent['title']) ?>" aria-label="<?= escape($listAccent['title']) ?>"></span>
                                    <?php endif; ?>
                                    <?php if (!empty($matchedCard['labels'])): ?>
                                        <div class="trello-label-stripes<?= $listAccent !== null ? ' has-list-accent' : '' ?>" aria-label="Trello-Labels">
                                            <?php foreach ($matchedCard['labels'] as $cardLabel): ?>
                                                <?php [$labelColorName, $labelColorHex] = trelloLabelColorDetails((string) ($cardLabel['color'] ?? '')); ?>
                                                <?php $labelTitle = (string) ($cardLabel['name'] ?? 'Unbenanntes Label'); ?>
                                                <span class="trello-label-stripe" style="background-color: <?= escape($labelColorHex) ?>" title="<?= escape('Farbe: ' . $labelColorName . ', Titel: "' . $labelTitle . '"') ?>" aria-label="<?= escape('Farbe: ' . $labelColorName . ', Titel: ' . $labelTitle) ?>"></span>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                    <header class="trello-result-heading">
                                    <span class="trello-drag-handle" draggable="true" title="Von hier auf eine andere Trello-Karte ziehen">⠿ Karte ziehen</span>
                                    <?php if ($matchedCardUrl !== ''): ?>
                                        <a href="<?= escape($matchedCardUrl) ?>" target="_blank" rel="noopener noreferrer"><strong><?= escape((string) ($matchedCard['name'] ?? 'Unbenannte Karte')) ?></strong> ↗</a>
                                    <?php else: ?>
                                        <strong><?= escape((string) ($matchedCard['name'] ?? 'Unbenannte Karte')) ?></strong>
                                    <?php endif; ?>
                                        <span><?= escape((string) ($matchedCard['listName'] ?? 'unbekannte Liste')) ?><?= !empty($matchedCard['closed']) ? ' · archiviert' : '' ?></span>
                                    </header>
                                    <div class="trello-similarity-grid" aria-label="Titelähnlichkeit">
                                        <div class="trello-similarity-cell"><span>Wortübereinstimmung</span><strong class="trello-metric-score <?= trelloMatchClass($match['words']) ?>"><?= $match['words'] ?> %</strong></div>
                                        <div class="trello-similarity-cell average"><span>Durchschnitt</span><strong class="trello-match <?= trelloMatchClass($match['average']) ?>"><?= $match['average'] ?> %</strong></div>
                                        <div class="trello-similarity-cell"><span>Zeichenübereinstimmung</span><strong class="trello-metric-score <?= trelloMatchClass($match['characters']) ?>"><?= $match['characters'] ?> %</strong></div>
                                        <div class="trello-similarity-cell" title="0 % bedeutet keine abweichenden Wörter; fehlende und zusätzliche Wörter erhöhen die Abweichung bis maximal 100 %."><span>Abweichung</span><strong class="trello-metric-score <?= trelloMatchClass(100 - $match['deviation']) ?>"><?= $match['deviation'] ?> %</strong></div>
                                    </div>
                                    <p class="publication-meta">Karten-ID <code><?= escape((string) ($matchedCard['id'] ?? 'unbekannt')) ?></code></p>
                                    <?php if ($jobs !== []): ?>
                                        <form method="post" class="trello-assign-job-form">
                                            <input type="hidden" name="action" value="link_trello_card">
                                            <input type="hidden" name="job_id" value="<?= (int) $jobs[0]['id'] ?>">
                                            <input type="hidden" name="trello_board_api_id" value="<?= escape($trelloBoardApiId) ?>">
                                            <input type="hidden" name="trello_card_id" value="<?= escape((string) ($matchedCard['id'] ?? '')) ?>">
                                            <p class="publication-meta">Offener Job: <?= escape(trim((string) $jobs[0]['title'] . ' – ' . (string) ($jobs[0]['company_name'] ?? ''))) ?></p>
                                            <button type="submit" <?= !$trelloReady ? 'disabled' : '' ?>>Job dieser Karte zuweisen</button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="post" class="trello-card-controls trello-card-manage">
                                        <input type="hidden" name="action" value="manage_trello_card">
                                        <input type="hidden" name="card_id" value="<?= escape((string) ($matchedCard['id'] ?? '')) ?>">
                                        <input type="hidden" name="trello_board_api_id" value="<?= escape($trelloBoardApiId) ?>">
                                        <label>Ziel-Liste
                                            <select name="target_list_id" required>
                                                <?php foreach ($trelloLists as $trelloList): ?>
                                                    <?php if (empty($trelloList['closed'])): ?>
                                                        <option value="<?= escape((string) $trelloList['id']) ?>" <?= (string) ($matchedCard['idList'] ?? '') === (string) $trelloList['id'] ? 'selected' : '' ?>><?= escape((string) $trelloList['name']) ?></option>
                                                    <?php endif; ?>
                                                <?php endforeach; ?>
                                            </select>
                                        </label>
                                        <button type="submit" name="card_operation" value="move">Verschieben</button>
                                        <?php if (!empty($matchedCard['closed'])): ?>
                                            <button type="submit" name="card_operation" value="restore">Wiederherstellen</button>
                                        <?php else: ?>
                                            <button type="submit" name="card_operation" value="archive">Archivieren</button>
                                        <?php endif; ?>
                                        <button type="submit" name="card_operation" value="delete" class="trello-delete-card">Trello-Karte löschen</button>
                                    </form>
                                    <details class="trello-attachments" data-card-id="<?= escape((string) ($matchedCard['id'] ?? '')) ?>" data-board-id="<?= escape($trelloBoardApiId) ?>">
                                        <summary>Anhänge nach Karten-ID anzeigen (höchste zuerst)</summary>
                                        <div class="trello-attachment-list" aria-live="polite">Beim Aufklappen werden die Anhänge von Trello geladen.</div>
                                    </details>
                                </article>
                            <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <form id="bulk-delete-form" method="post" onsubmit="return confirm('Ausgewählte Jobs und ihre Anzeigenzuordnungen wirklich aus der Datenbank löschen?');">
                    <input type="hidden" name="action" value="delete_jobs">
                    <button type="submit">Ausgewählte Jobs löschen</button>
                </form>
                <label><input id="select-all-jobs" type="checkbox"> Alle Jobs auf dieser Seite auswählen</label>

                <form class="sort-form" method="get">
                    <label for="platform">Plattform</label>
                    <select id="platform" name="platform">
                        <option value="">Alle Plattformen</option>
                        <?php foreach ($availablePlatforms as $availablePlatform): ?>
                            <option value="<?= escape($availablePlatform) ?>" <?= $platform === $availablePlatform ? 'selected' : '' ?>><?= escape($availablePlatform) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <label for="period">Zeitraum</label>
                    <select id="period" name="period">
                        <option value="all" <?= $period === 'all' ? 'selected' : '' ?>>Gesamter Zeitraum</option>
                        <option value="1" <?= $period === '1' ? 'selected' : '' ?>>Letzter Monat</option>
                        <option value="3" <?= $period === '3' ? 'selected' : '' ?>>Letzte 3 Monate</option>
                        <option value="6" <?= $period === '6' ? 'selected' : '' ?>>Letzte 6 Monate</option>
                    </select>
                    <label for="sort">Sortieren nach</label>
                    <select id="sort" name="sort">
                        <option value="recent" <?= $sort === 'recent' ? 'selected' : '' ?>>Neueste zuerst</option>
                        <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>Älteste zuerst</option>
                        <option value="title" <?= $sort === 'title' ? 'selected' : '' ?>>Titel A–Z</option>
                        <option value="company" <?= $sort === 'company' ? 'selected' : '' ?>>Company A–Z</option>
                    </select>
                    <button type="submit">Anwenden</button>
                </form>

                <?php if ($jobs === []): ?>
                    <p>Noch keine Jobs vorhanden.</p>
                <?php else: ?>
                    <?php foreach ($jobs as $jobIndex => $job): ?>
                        <?php
                        $companyName = trim((string) ($job['company_name'] ?? ''));
                        $normalizedCompanyName = lowercase(trim(preg_replace('/\s+/u', ' ', $companyName) ?? $companyName));
                        $isRecruitingCompany = isset($recruitingCompanyNamesByNormalized[$normalizedCompanyName]);
                        ?>
                        <article<?= $jobIndex === 0 ? ' id="first-job"' : '' ?> class="job" data-job-id="<?= (int) $job['id'] ?>" data-trello-search="<?= escape(trim((string) $job['title'] . ' ' . (string) ($job['company_name'] ?? '') . ' ' . (string) ($job['location'] ?? ''))) ?>">
                            <label><input class="job-select" form="bulk-delete-form" type="checkbox" name="job_ids[]" value="<?= (int) $job['id'] ?>"> Job auswählen</label>
                            <h2><?= escape($job['title']) ?></h2>
                            <p class="job-meta job-summary-meta">
                                <?= escape($companyName !== '' ? $companyName : 'Unternehmen unbekannt') ?><?php if ($isRecruitingCompany): ?> <span class="recruiting-company-tag" title="Als Recruiting-Firma von der normalen Job-Deduplizierung ausgenommen">Recruit</span><?php endif; ?>
                                <?php if ($job['location']): ?> · <?= escape($job['location']) ?><?php endif; ?>
                                <?php if ($job['work_mode']): ?> · <?= escape($job['work_mode']) ?><?php endif; ?>
                            </p>

                            <details>
                                <summary>Jobdaten bearbeiten</summary>
                                <form class="edit-form" method="post">
                                    <input type="hidden" name="action" value="save_job">
                                    <input type="hidden" name="job_id" value="<?= (int) $job['id'] ?>">
                                    <label>Titel<input name="title" maxlength="500" required value="<?= escape($job['title']) ?>"></label>
                                    <label>Unternehmen<input name="company" maxlength="255" value="<?= escape($job['company_name'] ?? '') ?>"></label>
                                    <label>Ort<input name="location" maxlength="255" value="<?= escape($job['location'] ?? '') ?>"></label>
                                    <label>Arbeitsmodell<input name="work_mode" maxlength="50" value="<?= escape($job['work_mode'] ?? '') ?>" placeholder="Remote, Hybrid, Vor Ort"></label>
                                    <label>Beschäftigungsart<input name="employment_type" maxlength="100" value="<?= escape($job['employment_type'] ?? '') ?>" placeholder="Vollzeit, Teilzeit, Befristet"></label>
                                    <label>Stellenbeschreibung<textarea name="description" rows="6" placeholder="Notizen zur Stelle, Anforderungen oder Ansprechpartner"><?= escape($job['description'] ?? '') ?></textarea></label>
                                    <button type="submit">Speichern</button>
                                </form>
                            </details>
                            <p class="job-meta">
                                Beobachtet: <?= escape($job['first_seen_at'] ?: 'unbekannt') ?>
                                bis <?= escape($job['last_seen_at'] ?: 'unbekannt') ?>
                                · <?= (int) $job['publication_count'] ?>
                                <?= (int) $job['publication_count'] === 1 ? 'Anzeigen-Link' : 'Anzeigen-Links' ?>
                            </p>

                            <?php foreach ($publicationsByJob[(int) $job['id']] ?? [] as $publication): ?>
                                <?php
                                $urlParts = parse_url($publication['url']);
                                $safeUrl = is_array($urlParts)
                                    && in_array(strtolower($urlParts['scheme'] ?? ''), ['http', 'https'], true);
                                $emailCount = (int) $publication['email_count'];
                                ?>
                                <div class="publication">
                                    <?php if ($safeUrl): ?>
                                        <a href="<?= escape(normalizeTrelloListingUrl($publication['url'])) ?>" target="_blank" rel="noopener noreferrer"
                                           aria-label="<?= escape($publication['platform']) ?>: Stellenanzeige öffnen">
                                            <?= escape($publication['platform']) ?> ↗
                                        </a>
                                        <?php if ($publication['external_id']): ?>
                                            <span class="publication-meta">· ID <?= escape($publication['external_id']) ?></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span><?= escape($publication['platform']) ?> – ungültiger Link</span>
                                    <?php endif; ?>
                                    <div class="publication-meta">
                                        <?php if ($publication['latest_email_date']): ?>
                                            E-Mail vom <?= escape($publication['latest_email_date']) ?>
                                            <?php if ($publication['latest_email_subject']): ?>
                                                · <?= escape($publication['latest_email_subject']) ?>
                                            <?php endif; ?>
                                            <?php if ($emailCount > 1): ?>
                                                · In <?= $emailCount ?> E-Mails erhalten
                                            <?php endif; ?>
                                        <?php else: ?>
                                            Keine verknüpfte E-Mail
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>

                            <details class="trello-assign">
                                <summary>Bestehender Trello-Karte zuordnen</summary>
                                <form method="post" class="sort-form">
                                    <input type="hidden" name="action" value="link_trello_card">
                                    <input type="hidden" name="job_id" value="<?= (int) $job['id'] ?>">
                                    <input type="hidden" name="trello_board_api_id" value="<?= escape($trelloBoardApiId) ?>">
                                    <label>Kartenlink oder Karten-ID<input name="trello_card_id" data-submit-on-enter required placeholder="https://trello.com/c/jMgjm9f6/…" value="<?= escape($singleSearchCardId) ?>"></label>
                                    <button type="submit" <?= !$trelloReady ? 'disabled' : '' ?>>Zuordnen</button>
                                    <label>Kartenbeschreibung (optional; wird bei Eingabe ersetzt)<textarea name="card_description" rows="8"></textarea></label>
                                </form>
                                <p class="publication-meta">Du kannst den sichtbaren Kartenlink einfügen. Der Teil nach `/c/` wird zur Suche verwendet.</p>
                                <p class="publication-meta">Mehrere DB-Jobs dürfen derselben Trello-Karte zugeordnet werden.</p>
                            </details>

                            <details class="trello-assign">
                                <summary>Neue Trello-Karte erstellen</summary>
                                <form method="post">
                                    <input type="hidden" name="action" value="create_trello_card">
                                    <input type="hidden" name="job_id" value="<?= (int) $job['id'] ?>">
                                    <input type="hidden" name="trello_board_api_id" value="<?= escape($trelloBoardApiId) ?>">
                                    <fieldset>
                                        <legend>Labels</legend>
                                        <div class="trello-labels">
                                            <?php foreach ($trelloLabels as $trelloLabel): ?>
                                                <?php
                                                $normalizedTrelloLabelName = lowercase(trim((string) $trelloLabel['name']));
                                                $trelloLabelHotkey = $trelloLabelHotkeys[$normalizedTrelloLabelName] ?? null;
                                                ?>
                                                <?php if (!in_array($normalizedTrelloLabelName, $automaticTrelloLabelNames, true) || $trelloLabelHotkey !== null): ?>
                                                    <label>
                                                        <input type="checkbox" name="trello_label_ids[]" value="<?= escape((string) $trelloLabel['id']) ?>"<?= $trelloLabelHotkey !== null ? ' data-hotkey-label="' . escape($trelloLabelHotkey) . '"' : '' ?>>
                                                        <?= escape((string) $trelloLabel['name']) ?>
                                                    </label>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                    <label for="card-description-<?= (int) $job['id'] ?>">Kartenbeschreibung</label>
                                    <textarea id="card-description-<?= (int) $job['id'] ?>" name="card_description" rows="8"></textarea>
                                    <button type="submit" <?= !$trelloReady || $trelloLists === [] ? 'disabled' : '' ?>>Karte erstellen und zuordnen</button>
                                    <label for="trello-list-<?= (int) $job['id'] ?>">Ziel-Liste</label>
                                    <select id="trello-list-<?= (int) $job['id'] ?>" name="trello_list_id" required>
                                        <?php foreach ($trelloLists as $trelloList): ?>
                                            <?php if (empty($trelloList['closed'])): ?>
                                                <option value="<?= escape((string) $trelloList['id']) ?>" <?= in_array(lowercase(trim((string) $trelloList['name'])), ['stellenanzeigen', 'stellenanzeige'], true) ? 'selected' : '' ?>><?= escape((string) $trelloList['name']) ?></option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </form>
                            </details>

                            <form method="post" class="job-delete-form" onsubmit="return confirm('Diesen Job und seine Anzeigenzuordnungen wirklich aus der Datenbank löschen?');">
                                <input type="hidden" name="action" value="delete_job">
                                <input type="hidden" name="job_id" value="<?= (int) $job['id'] ?>">
                                <button type="submit">Job aus der Datenbank löschen</button>
                            </form>
                        </article>
                    <?php endforeach; ?>

                    <?php if ($pageCount > 1): ?>
                        <nav class="pagination" aria-label="Seitennavigation">
                            <?php if ($pageNumber > 1): ?>
                                <a href="?page=<?= $pageNumber - 1 ?>&amp;sort=<?= escape($sort) ?>&amp;platform=<?= escape($platform) ?>&amp;period=<?= escape($period) ?>">← Vorherige Seite</a>
                            <?php else: ?>
                                <span></span>
                            <?php endif; ?>
                            <span>Seite <?= $pageNumber ?> von <?= $pageCount ?></span>
                            <?php if ($pageNumber < $pageCount): ?>
                                <a href="?page=<?= $pageNumber + 1 ?>&amp;sort=<?= escape($sort) ?>&amp;platform=<?= escape($platform) ?>&amp;period=<?= escape($period) ?>">Nächste Seite →</a>
                            <?php endif; ?>
                        </nav>
                    <?php endif; ?>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </main>
    <script>
        const selectAllJobs = document.getElementById('select-all-jobs');
        const jobCheckboxes = () => Array.from(document.querySelectorAll('.job-select'));
        const ajaxStatus = document.getElementById('ajax-status');
        const jobCount = document.getElementById('unassigned-job-count');

        const trelloSearchForm = document.getElementById('trello-search-form');
        const trelloSearchInput = document.getElementById('trello-search');
        const recruitingCompanyNames = new Set(<?= json_encode(array_keys($recruitingCompanyNamesByNormalized), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>);
        const normalizeRecruitingCompany = (name) => String(name || '').trim().replace(/\s+/g, ' ').toLocaleLowerCase('de-DE');
        const pageUrl = new URL(window.location.href);
        if (pageUrl.searchParams.has('trello_search') || !document.querySelector('[data-trello-search]')) {
            const savedActionNotice = sessionStorage.getItem('trello-action-notice');
            if (savedActionNotice) {
                sessionStorage.removeItem('trello-action-notice');
                try {
                    const notice = JSON.parse(savedActionNotice);
                    showStatus(notice.message, false, notice.card_url || '');
                } catch (error) {
                    sessionStorage.removeItem('trello-action-notice');
                }
            }
        }
        const firstJobSearch = document.querySelector('[data-trello-search]')?.dataset.trelloSearch?.trim();
        if (trelloSearchForm && trelloSearchInput && firstJobSearch && !new URLSearchParams(window.location.search).has('trello_search')) {
            trelloSearchInput.value = firstJobSearch;
            trelloSearchForm.requestSubmit();
        }

        const trelloFocusAction = trelloSearchForm?.dataset.trelloFocus;
        if (trelloFocusAction) {
            if (trelloFocusAction === 'assign') {
                document.querySelector('.trello-assign-job-form button[type="submit"]')?.focus();
            } else {
                const actionInput = document.querySelector(`.job input[name="action"][value="${trelloFocusAction === 'create' ? 'create_trello_card' : 'link_trello_card'}"]`);
                const actionForm = actionInput?.closest('form');
                const actionDetails = actionForm?.closest('details');
                if (actionForm && actionDetails) {
                    actionDetails.open = true;
                    if (trelloFocusAction === 'create') {
                        const listingLink = document.querySelector('.job .publication a[href]');
                        if (listingLink) {
                            window.open(listingLink.href, '_blank', 'noopener,noreferrer');
                        }
                    }
                    if (trelloFocusAction === 'create') {
                        actionForm.querySelector('textarea[name="card_description"]')?.focus();
                    } else if (trelloFocusAction === 'link') {
                        actionForm.querySelector('button[type="submit"]')?.focus();
                    }
                }
            }
        }

        function searchNextJob() {
            if (!trelloSearchForm || !trelloSearchInput) return;
            const nextJobSearch = document.querySelector('[data-trello-search]')?.dataset.trelloSearch?.trim();
            if (nextJobSearch) {
                trelloSearchInput.value = nextJobSearch;
                trelloSearchForm.requestSubmit();
                return;
            }
            const nextUrl = new URL(window.location.href);
            nextUrl.searchParams.delete('trello_search');
            window.location.assign(nextUrl);
        }

        function setJobCount(delta) {
            const count = Math.max(0, Number(jobCount.dataset.count || 0) + delta);
            jobCount.dataset.count = String(count);
            jobCount.textContent = `${count.toLocaleString('de-DE')} nicht zugeordnete Jobs`;
        }

        function showStatus(message, isError = false, cardUrl = '') {
            ajaxStatus.replaceChildren(document.createTextNode(message));
            if (cardUrl) {
                ajaxStatus.append(document.createTextNode(' '));
                const link = document.createElement('a');
                link.href = cardUrl;
                link.target = '_blank';
                link.rel = 'noopener noreferrer';
                link.textContent = 'Karte in Trello öffnen ↗';
                ajaxStatus.append(link);
            }
            ajaxStatus.classList.toggle('success', !isError);
            ajaxStatus.hidden = false;
        }

        function chooseTitleDecision(details) {
            return new Promise((resolve) => {
                const dialog = document.createElement('dialog');
                dialog.className = 'title-decision-dialog';
                dialog.setAttribute('aria-labelledby', 'title-decision-heading');
                const heading = document.createElement('h2');
                heading.id = 'title-decision-heading';
                heading.textContent = 'Trello-Kartentitel';
                const message = document.createElement('p');
                message.append('Aktuell: ');
                const currentTitle = document.createElement('strong');
                currentTitle.textContent = details.card_name || '(ohne Titel)';
                message.append(currentTitle, document.createElement('br'), 'Vorgesehen: ');
                const proposedTitle = document.createElement('strong');
                proposedTitle.textContent = details.job_title || '(ohne Titel)';
                message.append(proposedTitle);
                const actions = document.createElement('div');
                actions.className = 'title-decision-actions';
                const choices = [
                    ['cancel', 'Abbrechen'],
                    ['keep', 'Nicht überschreiben'],
                    ['override', 'Überschreiben'],
                ];
                for (const [value, label] of choices) {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.textContent = label;
                    button.addEventListener('click', () => dialog.close(value));
                    actions.append(button);
                    if (value === 'cancel') button.autofocus = true;
                }
                dialog.append(heading, message, actions);
                dialog.addEventListener('close', () => {
                    resolve(dialog.returnValue === 'override' || dialog.returnValue === 'keep' ? dialog.returnValue : null);
                    dialog.remove();
                }, { once: true });
                document.body.append(dialog);
                dialog.showModal();
            });
        }

        document.querySelectorAll('.trello-attachments').forEach((details) => {
            details.addEventListener('toggle', async () => {
                if (!details.open || details.dataset.loaded === 'true') return;
                const list = details.querySelector('.trello-attachment-list');
                list.textContent = 'Anhänge werden geladen …';
                const requestData = new FormData();
                requestData.set('action', 'get_trello_card_attachments');
                requestData.set('card_id', details.dataset.cardId || '');
                requestData.set('trello_board_api_id', details.dataset.boardId || '');
                try {
                    const response = await fetch(window.location.pathname, {
                        method: 'POST',
                        body: requestData,
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    });
                    const result = await response.json();
                    if (!response.ok || !result.success) throw new Error(result.message || 'Die Anhänge konnten nicht geladen werden.');
                    const attachments = Array.isArray(result.attachments) ? result.attachments : [];
                    attachments.sort((left, right) => String(right.id || '').localeCompare(String(left.id || '')));
                    list.replaceChildren();
                    details.dataset.loaded = 'true';
                    if (attachments.length === 0) {
                        list.textContent = 'Keine Anhänge auf dieser Karte.';
                        return;
                    }
                    const items = document.createElement('ol');
                    items.className = 'trello-attachment-list';
                    for (const attachment of attachments) {
                        const item = document.createElement('li');
                        const id = document.createElement('code');
                        id.textContent = String(attachment.id || 'ohne ID');
                        item.append(id, document.createTextNode(` · ${attachment.name || 'Anhang ohne Namen'} · `));
                        const url = String(attachment.url || '');
                        let safeUrl = false;
                        try {
                            safeUrl = ['http:', 'https:'].includes(new URL(url).protocol);
                        } catch (error) {
                            safeUrl = false;
                        }
                        if (safeUrl) {
                            const link = document.createElement('a');
                            link.href = url;
                            link.target = '_blank';
                            link.rel = 'noopener noreferrer';
                            link.textContent = url;
                            item.append(link);
                        } else {
                            item.append(document.createTextNode(url || 'Kein URL-Wert'));
                        }
                        if (attachment.date) item.append(document.createTextNode(` · ${attachment.date}`));
                        items.append(item);
                    }
                    list.append(items);
                } catch (error) {
                    list.textContent = error.message || 'Die Anhänge konnten nicht geladen werden.';
                }
            });
        });

        let draggedTrelloCardId = '';
        document.querySelectorAll('.trello-drag-handle[draggable="true"]').forEach((dragHandle) => {
            const sourceCard = dragHandle.closest('.trello-result-card');
            dragHandle.addEventListener('dragstart', (event) => {
                if (!sourceCard) {
                    event.preventDefault();
                    return;
                }
                draggedTrelloCardId = sourceCard.dataset.trelloCardId || '';
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', draggedTrelloCardId);
                const cardBounds = sourceCard.getBoundingClientRect();
                event.dataTransfer.setDragImage(sourceCard, event.clientX - cardBounds.left, event.clientY - cardBounds.top);
                sourceCard.classList.add('is-dragging');
            });
            dragHandle.addEventListener('dragend', () => {
                draggedTrelloCardId = '';
                document.querySelectorAll('.trello-result-card').forEach((item) => item.classList.remove('is-drop-target', 'is-dragging'));
            });
        });
        document.querySelectorAll('.trello-result-card').forEach((cardElement) => {
            cardElement.addEventListener('dragover', (event) => {
                const sourceId = draggedTrelloCardId || event.dataTransfer.getData('text/plain');
                if (sourceId && sourceId !== cardElement.dataset.trelloCardId) {
                    event.preventDefault();
                    event.dataTransfer.dropEffect = 'move';
                    cardElement.classList.add('is-drop-target');
                }
            });
            cardElement.addEventListener('dragleave', (event) => {
                if (!cardElement.contains(event.relatedTarget)) cardElement.classList.remove('is-drop-target');
            });
            cardElement.addEventListener('drop', async (event) => {
                event.preventDefault();
                cardElement.classList.remove('is-drop-target');
                const sourceId = draggedTrelloCardId || event.dataTransfer.getData('text/plain');
                const targetId = cardElement.dataset.trelloCardId || '';
                if (!sourceId || !targetId || sourceId === targetId) return;
                const sourceCard = document.querySelector(`.trello-result-card[data-trello-card-id="${CSS.escape(sourceId)}"]`);
                const sourceName = sourceCard?.querySelector('.trello-result-heading strong')?.textContent.trim() || 'Quellkarte';
                const targetName = cardElement.querySelector('.trello-result-heading strong')?.textContent.trim() || 'Zielkarte';
                if (!window.confirm(`„${sourceName}“ auf „${targetName}“ zusammenführen? Die Quellkarte wird nach der Übertragung gelöscht.`)) return;
                const requestData = new FormData();
                requestData.set('action', 'merge_trello_cards');
                requestData.set('source_card_id', sourceId);
                requestData.set('target_card_id', targetId);
                requestData.set('trello_board_api_id', cardElement.dataset.boardId || '');
                showStatus('Trello-Karten werden zusammengeführt …');
                try {
                    const response = await fetch(window.location.pathname, {
                        method: 'POST',
                        body: requestData,
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    });
                    const result = await response.json();
                    if (!response.ok || !result.success) throw new Error(result.message || 'Die Karten konnten nicht zusammengeführt werden.');
                    const mergedNotice = `Karten zusammengeführt: ${result.attachments_copied} Anhänge übertragen, ${result.attachments_skipped} Duplikate ausgelassen, ${result.labels_added} Labels ergänzt.`;
                    sessionStorage.setItem('trello-action-notice', JSON.stringify({ message: mergedNotice, card_url: '' }));
                    window.location.reload();
                } catch (error) {
                    showStatus(error.message || 'Die Karten konnten nicht zusammengeführt werden.', true);
                }
            });
        });

        document.querySelectorAll('.trello-card-manage').forEach((form) => {
            form.addEventListener('submit', (event) => {
                if (event.submitter?.value === 'delete'
                    && !window.confirm('Diese Trello-Karte endgültig löschen? Das lässt sich in Trello nicht rückgängig machen.')) {
                    event.preventDefault();
                }
            });
        });

        selectAllJobs?.addEventListener('change', () => {
            jobCheckboxes().forEach((checkbox) => { checkbox.checked = selectAllJobs.checked; });
        });
        jobCheckboxes().forEach((checkbox) => checkbox.addEventListener('change', () => {
            selectAllJobs.checked = jobCheckboxes().length > 0 && jobCheckboxes().every((item) => item.checked);
        }));
        document.getElementById('bulk-delete-form')?.addEventListener('submit', (event) => {
            if (jobCheckboxes().every((checkbox) => !checkbox.checked)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                alert('Wähle zuerst mindestens einen Job aus.');
            }
        });

        document.querySelectorAll('[data-submit-on-enter]').forEach((input) => {
            input.addEventListener('keydown', (event) => {
                if (event.key !== 'Enter' || event.isComposing) return;
                event.preventDefault();
                const form = input.closest('form');
                const submitButton = form?.querySelector('button[type="submit"]');
                if (form && submitButton && !submitButton.disabled) form.requestSubmit(submitButton);
            });
        });

        document.querySelectorAll('.job form input[name="action"][value="create_trello_card"]')
            .forEach((actionInput) => {
                const form = actionInput.closest('form');
                const description = form?.querySelector('textarea[name="card_description"]');
                const submitButton = form?.querySelector('button[type="submit"]');
                description?.addEventListener('keydown', (event) => {
                    if (event.key !== 'Escape') return;
                    event.preventDefault();
                    submitButton?.focus();
                });
            });

        document.querySelectorAll('.job select[name="trello_list_id"]').forEach((listSelect) => {
            const createForm = listSelect.closest('form');
            const classificationLabels = {
                'abweichender stack': 'a',
                'unterqualifiziert': 'u',
            };
            const syncListLabel = () => {
                const listName = listSelect.selectedOptions[0]?.textContent.trim().toLocaleLowerCase('de-DE') || '';
                for (const [targetList, hotkey] of Object.entries(classificationLabels)) {
                    const checkbox = createForm?.querySelector(`[data-hotkey-label="${hotkey}"]`);
                    if (checkbox) checkbox.checked = listName === targetList;
                }
            };
            listSelect.addEventListener('change', syncListLabel);
            syncListLabel();
        });

        document.querySelectorAll('.job').forEach((job) => {
            const trelloAssignmentPanels = Array.from(job.querySelectorAll('details.trello-assign'));
            trelloAssignmentPanels.forEach((panel) => {
                panel.addEventListener('toggle', () => {
                    if (!panel.open) return;
                    trelloAssignmentPanels.forEach((otherPanel) => {
                        if (otherPanel !== panel) otherPanel.open = false;
                    });
                });
            });
        });

        document.addEventListener('keydown', (event) => {
            if (event.altKey || event.ctrlKey || event.metaKey || event.repeat) return;
            const target = event.target;
            const key = event.key.toLowerCase();
            if (!['d', 'n', 'u', 'a', 'ü', 't', 'r'].includes(key)) return;
            if (target instanceof Element && (
                target.closest('input, textarea, [contenteditable="true"]')
                || (target.closest('select') && !['u', 'a', 'ü', 'r'].includes(key))
            )) return;

            const firstJob = document.querySelector('.job');
            if (!firstJob) return;
            event.preventDefault();
            if (key === 't') {
                const assignmentPanels = Array.from(firstJob.querySelectorAll('details.trello-assign'));
                const existingCardPanel = assignmentPanels[0];
                const createCardPanel = assignmentPanels[1];
                const descriptionField = createCardPanel?.querySelector('textarea[name="card_description"]');
                if (!createCardPanel || !descriptionField) {
                    showStatus('Das Formular zum Erstellen einer Trello-Karte wurde nicht gefunden.', true);
                    return;
                }
                if (existingCardPanel) existingCardPanel.open = false;
                createCardPanel.open = true;
                descriptionField.focus();
                const listingLink = firstJob.querySelector('.publication a[href]');
                if (listingLink) window.open(listingLink.href, '_blank', 'noopener,noreferrer');
                return;
            }
            if (['u', 'a', 'r'].includes(key)) {
                const hotkeyCheckbox = firstJob.querySelector(`[data-hotkey-label="${key}"]`);
                if (!hotkeyCheckbox) {
                    showStatus(`Für „${key}“ wurde kein passendes Trello-Label gefunden.`, true);
                    return;
                }
            }
            if (key === 'd') {
                firstJob.querySelector('.job-delete-form')?.requestSubmit();
                return;
            }

            const createForm = firstJob.querySelector('form input[name="action"][value="create_trello_card"]')?.closest('form');
            const listSelect = createForm?.querySelector('select[name="trello_list_id"]');
            const createButton = createForm?.querySelector('button[type="submit"]');
            const requestedListNames = key === 'a'
                ? ['abweichender stack']
                : (key === 'u'
                    ? ['unterqualifiziert']
                    : (key === 'r'
                        ? ['uninteressant', 'uninteressant/suspekt/absurd']
                        : (key === 'ü' ? ['uninteressant/suspekt/absurd', 'uninteressant'] : ['nicht mehr vorhanden'])));
            const normalizeListName = (name) => name.trim().toLocaleLowerCase('de-DE').replace(/\s*\/\s*/g, '/');
            const targetList = Array.from(listSelect?.options ?? []).find((option) =>
                requestedListNames.includes(normalizeListName(option.textContent))
            );
            if (!createForm || !listSelect || !targetList) {
                showStatus(`Keine passende offene Trello-Liste gefunden: ${requestedListNames.map((name) => `„${name}“`).join(' oder ')}.`, true);
                return;
            }
            if (!createButton || createButton.disabled) {
                showStatus('Die Trello-Karte kann gerade nicht erstellt werden.', true);
                return;
            }
            listSelect.value = targetList.value;
            if (key === 'a' || key === 'u' || key === 'r') {
                for (const labelKey of ['a', 'u', 'r']) {
                    const checkbox = createForm.querySelector(`[data-hotkey-label="${labelKey}"]`);
                    if (checkbox) checkbox.checked = labelKey === key;
                }
            }
            createForm.closest('details')?.setAttribute('open', '');
            createForm.requestSubmit(createButton);
        });

        document.querySelectorAll('.job form, #bulk-delete-form, form.trello-assign-job-form').forEach((form) => {
            form.addEventListener('submit', async (event) => {
                if (event.defaultPrevented) return;
                event.preventDefault();
                const submitButton = form.querySelector('button[type="submit"], button:not([type])');
                if (submitButton?.disabled) return;
                if (submitButton) submitButton.disabled = true;
                form.setAttribute('aria-busy', 'true');
                const submittedData = new FormData(form);
                const submittedJobIds = submittedData.getAll('job_ids[]').map(String);
                const submittedJobId = submittedData.get('job_id');
                if (submittedJobId) submittedJobIds.push(String(submittedJobId));
                try {
                    let response = await fetch(window.location.pathname, {
                        method: 'POST',
                        body: submittedData,
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    });
                    let result = await response.json();
                    if (result.confirm_title_override) {
                        const confirmDetails = result.confirm_title_override;
                        const titleDecision = await chooseTitleDecision(confirmDetails);
                        if (titleDecision === null) throw new Error('Zuordnung abgebrochen.');
                        submittedData.set('title_decision', titleDecision);
                        response = await fetch(window.location.pathname, {
                            method: 'POST',
                            body: submittedData,
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                        });
                        result = await response.json();
                    }
                    if (!response.ok || !result.success) throw new Error(result.message || 'Die Aktion ist fehlgeschlagen.');

                    if (result.title !== undefined) {
                        const article = form.closest('.job');
                        article.querySelector('h2').textContent = result.title;
                        const summary = article.querySelector('.job-summary-meta');
                        const companyName = result.company || '';
                        summary.replaceChildren(document.createTextNode(companyName || 'Unternehmen unbekannt'));
                        if (recruitingCompanyNames.has(normalizeRecruitingCompany(companyName))) {
                            const recruitingTag = document.createElement('span');
                            recruitingTag.className = 'recruiting-company-tag';
                            recruitingTag.title = 'Als Recruiting-Firma von der normalen Job-Deduplizierung ausgenommen';
                            recruitingTag.textContent = 'Recruit';
                            summary.append(document.createTextNode(' '), recruitingTag);
                        }
                        if (result.location) summary.append(document.createTextNode(` · ${result.location}`));
                        if (result.work_mode) summary.append(document.createTextNode(` · ${result.work_mode}`));
                        article.dataset.trelloSearch = [result.title, result.company, result.location].filter(Boolean).join(' ').trim();
                        article.querySelector('details').open = false;
                        showStatus('Jobdaten gespeichert.');
                        if (trelloSearchForm && trelloSearchInput) {
                            trelloSearchInput.value = article.dataset.trelloSearch;
                            trelloSearchForm.requestSubmit();
                        }
                    } else if (result.deleted !== undefined) {
                        submittedJobIds.forEach((jobId) => document.querySelector(`.job[data-job-id="${CSS.escape(jobId)}"]`)?.remove());
                        setJobCount(-result.deleted);
                        if (selectAllJobs) selectAllJobs.checked = false;
                        showStatus(`${result.deleted} Job(s) gelöscht.`);
                        searchNextJob();
                    } else if (result.action === 'linked' || result.action === 'created') {
                        const linkedJobId = String(result.job_id ?? submittedJobId ?? '');
                        const linkedJob = form.closest('.job')
                            || document.querySelector(`.job[data-job-id="${CSS.escape(linkedJobId)}"]`);
                        linkedJob?.remove();
                        setJobCount(-1);
                        const message = result.action === 'created'
                            ? (result.attachment_warning ? 'Trello-Karte erstellt und Job zugeordnet. Ein Anzeigen-Link konnte nicht angehängt werden.' : 'Trello-Karte erstellt und Job zugeordnet.')
                            : (result.attachment_warning ? 'Job zugeordnet. Ein Anzeigen-Link konnte nicht angehängt werden.' : 'Job wurde einer Trello-Karte zugeordnet.');
                        sessionStorage.setItem('trello-action-notice', JSON.stringify({ message, card_url: result.card_url || '' }));
                        searchNextJob();
                    }
                } catch (error) {
                    showStatus(error.message || 'Die Aktion ist fehlgeschlagen.', true);
                } finally {
                    form.removeAttribute('aria-busy');
                    if (submitButton?.isConnected) submitButton.disabled = false;
                }
            });
        });
    </script>
</body>
</html>
