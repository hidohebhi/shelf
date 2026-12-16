<?php
declare(strict_types=1);

function amiibo_api_url(): string
{
    return rtrim(getenv('AMIIBO_API_URL') ?: 'https://amiiboapi.org/api', '/');
}

function import_amiibo(PDO $db, ?array $records = null): array
{
    if ($records === null) {
        $context = stream_context_create([
            'http' => [
                'timeout' => 90,
                'follow_location' => 1,
                'max_redirects' => 10,
                'header' => "Accept: application/json\r\n",
            ],
        ]);
        $response = @file_get_contents(amiibo_api_url() . '/amiibo/?showusage', false, $context);
        if ($response === false) {
            $error = error_get_last();
            throw new RuntimeException($error['message'] ?? 'Unable to fetch the amiibo catalog');
        }
        $payload = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
        if (!isset($payload['amiibo']) || !is_array($payload['amiibo'])) {
            throw new RuntimeException('Amiibo API response did not contain a catalog');
        }
        $records = $payload['amiibo'];
    }

    $db->beginTransaction();
    try {
        $items = [];
        foreach ($db->query('SELECT * FROM items WHERE external_id IS NOT NULL')->fetchAll() as $item) {
            $items[$item['external_id']] = $item;
        }
        $links = [];
        foreach ($db->query('SELECT amiibo_id, game_id FROM compat')->fetchAll() as $link) {
            $links[$link['amiibo_id'] . ':' . $link['game_id']] = true;
        }
        $stats = ['amiibo' => 0, 'games' => 0, 'links' => 0];
        $insertItem = $db->prepare(
            'INSERT INTO items (external_id, kind, name, series, image_url, platform)
             VALUES (:external_id, :kind, :name, :series, :image_url, :platform)'
        );
        $updateItem = $db->prepare(
            'UPDATE items SET kind = :kind, name = :name, series = COALESCE(:series, series),
             image_url = COALESCE(:image_url, image_url), platform = COALESCE(:platform, platform)
             WHERE id = :id'
        );
        $insertLink = $db->prepare(
            'INSERT OR IGNORE INTO compat (amiibo_id, game_id, usage)
             VALUES (:amiibo_id, :game_id, :usage)'
        );

        $upsert = static function (string $externalId, array $fields) use (
            &$items,
            $insertItem,
            $updateItem,
            $db
        ): array {
            if (isset($items[$externalId])) {
                $item = $items[$externalId];
                $updateItem->execute($fields + ['id' => $item['id']]);
                foreach (['kind', 'name'] as $required) {
                    $item[$required] = $fields[$required];
                }
                foreach (['series', 'image_url', 'platform'] as $optional) {
                    if ($fields[$optional] !== null) {
                        $item[$optional] = $fields[$optional];
                    }
                }
                $items[$externalId] = $item;
                return [$item, false];
            }

            $insertItem->execute(['external_id' => $externalId] + $fields);
            $item = $fields + [
                'id' => (int)$db->lastInsertId(),
                'external_id' => $externalId,
            ];
            $items[$externalId] = $item;
            return [$item, true];
        };

        foreach ($records as $record) {
            if (!isset($record['head'], $record['tail'], $record['name'])) {
                continue;
            }
            $externalId = 'amiibo:' . $record['head'] . $record['tail'];
            $amiiboFields = [
                'kind' => 'amiibo',
                'name' => (string)$record['name'],
                'series' => $record['amiiboSeries'] ?? null,
                'image_url' => $record['image'] ?? null,
                'platform' => null,
            ];
            [$amiibo, $created] = $upsert($externalId, $amiiboFields);
            $stats['amiibo'] += (int)$created;

            foreach (['gamesSwitch' => 'Switch', 'games3DS' => '3DS', 'gamesWiiU' => 'Wii U'] as $key => $platform) {
                foreach (($record[$key] ?? []) as $game) {
                    if (!isset($game['gameName'])) {
                        continue;
                    }
                    $name = (string)$game['gameName'];
                    $gameExternalId = 'game:' . $platform . ':' . strtolower($name);
                    $gameFields = [
                        'kind' => 'game',
                        'name' => $name,
                        'series' => null,
                        'image_url' => null,
                        'platform' => $platform,
                    ];
                    [$gameItem, $created] = $upsert($gameExternalId, $gameFields);
                    $stats['games'] += (int)$created;
                    $key = $amiibo['id'] . ':' . $gameItem['id'];
                    if (isset($links[$key])) {
                        continue;
                    }
                    $usages = [];
                    foreach (($game['amiiboUsage'] ?? []) as $usage) {
                        $text = trim((string)($usage['Usage'] ?? $usage['usage'] ?? ''));
                        if ($text !== '') {
                            $usages[] = $text;
                        }
                    }
                    $insertLink->execute([
                        'amiibo_id' => $amiibo['id'],
                        'game_id' => $gameItem['id'],
                        'usage' => $usages ? implode('; ', $usages) : null,
                    ]);
                    $links[$key] = true;
                    $stats['links']++;
                }
            }
        }
        $db->commit();
        return $stats;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}
