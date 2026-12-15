<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\RevokeRecordShare;
use App\Features\PromiseTracker\Actions\Shares\RevokeShareAccountLink;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Models\RecordShareAccountLink;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

trait ManagesPromiseSharing
{
    #[Locked]
    public string $shareUrl = '';

    #[Locked]
    public ?string $createdShareId = null;

    public string $messageTemplate = 'balance_update';

    public string $messageLocale = 'en';

    public string $shareRecipientPartyId = '';

    public string $shareExpiresAt = '';

    public function mountManagesPromiseSharing(): void
    {
        // Visible pre-selection only: a sole counterparty, or the sole
        // primary when exactly one exists. The owner can always change it;
        // creation still goes through the canonical recipient resolution.
        $links = $this->record->partyLinks()
            ->where('role', PartyRole::Counterparty->value)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->get(['party_id', 'is_primary']);
        $primary = $links->where('is_primary', true)->values();
        $default = $links->count() === 1 ? $links->first() : ($primary->count() === 1 ? $primary->first() : null);
        $this->shareRecipientPartyId = $default !== null ? (string) $default->party_id : '';
    }

    public function createShare(CreateRecordShare $createRecordShare): void
    {
        $result = $createRecordShare->handle($this->user(), $this->record, CreateRecordShareData::fromInput([
            'recipientPartyId' => $this->shareRecipientPartyId !== '' ? $this->shareRecipientPartyId : null,
            'expiresAt' => $this->shareExpiresAt !== '' ? $this->shareExpiresAt : null,
        ]));
        $this->shareUrl = route('shares.show', ['token' => $result['token']]);
        $this->createdShareId = (string) $result['share']->getKey();
        $this->record->refresh();
    }

    public function revokeShare(string $shareId, RevokeRecordShare $revokeRecordShare): void
    {
        abort_unless(Str::isUuid($shareId), 404);
        $share = $this->record->shares()->whereKey($shareId)->firstOrFail();
        $revokeRecordShare->handle($this->user(), $share);
        $this->record->refresh();
    }

    public function revokeShareAccountLink(string $linkId, RevokeShareAccountLink $revokeLink): void
    {
        abort_unless(Str::isUuid($linkId), 404);
        $link = RecordShareAccountLink::query()
            ->whereHas('share', fn ($query) => $query->where('record_id', $this->record->getKey()))
            ->whereKey($linkId)
            ->firstOrFail();
        $revokeLink->handle($this->user(), $link);
        $this->record->refresh();
    }
}
