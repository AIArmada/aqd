<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\EntryPoints\Livewire\Promises;

use App\Features\PromiseTracker\Actions\Data\CreateRecordShareData;
use App\Features\PromiseTracker\Actions\Shares\CreateRecordShare;
use App\Features\PromiseTracker\Actions\Shares\RevokeRecordShare;
use Illuminate\Support\Facades\Gate;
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

    public function createShare(CreateRecordShare $createRecordShare): void
    {
        $result = $createRecordShare->handle($this->user(), $this->record, CreateRecordShareData::fromInput([]));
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

    public function requestPauseMessage(): void
    {
        Gate::authorize('update', $this->record);
        $this->messageTemplate = 'hardship_request';
    }
}
