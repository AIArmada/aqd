<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use Illuminate\Support\Str;
use JsonException;

final readonly class ProfileExportManifest
{
    /**
     * @param  list<string>  $recordIds
     * @param  list<string>  $attachmentIds
     * @param  list<string>  $activityIds
     * @param  list<string>  $partyIds
     */
    public function __construct(
        public string $profileId,
        public string $userId,
        public array $recordIds,
        public array $attachmentIds,
        public array $activityIds,
        public array $partyIds,
    ) {}

    public function toJson(): string
    {
        return json_encode([
            'profile_id' => $this->profileId,
            'user_id' => $this->userId,
            'record_ids' => $this->recordIds,
            'attachment_ids' => $this->attachmentIds,
            'activity_ids' => $this->activityIds,
            'party_ids' => $this->partyIds,
        ], JSON_THROW_ON_ERROR);
    }

    public static function fromJson(string $json): ?self
    {
        try {
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($data) || count($data) !== 6
            || ! is_string($data['profile_id'] ?? null) || ! Str::isUuid($data['profile_id'])
            || ! is_string($data['user_id'] ?? null) || ! Str::isUuid($data['user_id'])) {
            return null;
        }

        $records = self::ids($data['record_ids'] ?? null);
        $attachments = self::ids($data['attachment_ids'] ?? null);
        $activities = self::ids($data['activity_ids'] ?? null);
        $parties = self::ids($data['party_ids'] ?? null);
        if ($records === null || $attachments === null || $activities === null || $parties === null) {
            return null;
        }

        return new self($data['profile_id'], $data['user_id'], $records, $attachments, $activities, $parties);
    }

    /** @return list<string>|null */
    private static function ids(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }

        $ids = [];
        foreach ($value as $id) {
            if (! is_string($id) || ! Str::isUuid($id) || strtolower($id) !== $id || isset($ids[$id])) {
                return null;
            }

            $ids[$id] = $id;
        }

        return array_values($ids);
    }
}
