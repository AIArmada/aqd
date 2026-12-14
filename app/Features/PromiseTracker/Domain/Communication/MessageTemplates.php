<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Communication;

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use App\Features\PromiseTracker\Domain\Enums\Direction;
use App\Features\PromiseTracker\Domain\Enums\MoneyEntry;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Enums\ObligationStatus;
use App\Features\PromiseTracker\Domain\Enums\PartyRole;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Domain\Queries\MoneyBalanceQuery;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Record;
use Carbon\CarbonInterface;

final readonly class MessageTemplates
{
    public function __construct(private MoneyBalanceQuery $moneyBalanceQuery) {}

    /** @return array{templates: list<string>, selected: string, message: string, whatsAppUrl: ?string} */
    public function preview(string $locale, string $template, Record $record, Obligation $obligation, ?string $shareUrl = null): array
    {
        $locale = in_array($locale, ['en', 'ms'], true) ? $locale : 'en';
        $empty = ['templates' => [], 'selected' => '', 'message' => '', 'whatsAppUrl' => null];
        $obligation->loadMissing(['moneySubject', 'shares']);
        if ($obligation->record_id !== $record->getKey() || $obligation->moneySubject === null || $obligation->shares->isNotEmpty()) {
            return $empty;
        }

        $counterparties = $record->partyLinks()->where('role', PartyRole::Counterparty->value)->with('party.contacts')->get();
        $party = $counterparties->count() === 1 ? $counterparties->first()?->party : null;
        if ($party === null) {
            return $empty;
        }

        $currency = $obligation->moneySubject->currency;
        $balance = $this->moneyBalanceQuery->forObligation($obligation)[$currency] ?? 0;
        $direction = $obligation->direction->forBalance($balance);
        $due = $obligation->due_on;
        $profile = $record->profile()->firstOrFail();
        $today = today($profile->timezone)->toDateString();
        $templates = ['balance_update'];
        if (! $record->is_archived && $obligation->status === ObligationStatus::Open && $balance !== 0) {
            if ($direction === Direction::Receivable) {
                $templates[] = 'gentle_reminder';
                if ($due !== null && $due->toDateString() < $today) {
                    $templates[] = 'firm_reminder';
                }
            } else {
                $templates[] = 'hardship_request';
            }
        }

        $movements = $obligation->moneyMovements()->where('status', MovementStatus::Confirmed->value)->where('currency', $currency);
        $receipt = (clone $movements)->where('entry', MoneyEntry::Collection->value)->first();
        $forgiveness = (clone $movements)->where('entry', MoneyEntry::Forgiveness->value)->first();
        if ($receipt !== null) {
            $templates[] = 'receipt_thanks';
        }
        if ($forgiveness !== null) {
            $templates[] = 'forgiveness_notice';
        }
        if ($shareUrl !== null && $shareUrl !== '') {
            $templates[] = 'share_invite';
        }

        $template = in_array($template, $templates, true) ? $template : 'balance_update';
        $movement = match ($template) {
            'receipt_thanks' => $receipt,
            'forgiveness_notice' => $forgiveness,
            default => null,
        };
        $formattedBalance = Money::display(abs($balance), $currency);
        $position = match (true) {
            $balance === 0 => (string) __('templates.zero_balance', [], $locale),
            $direction === Direction::Payable => (string) __('templates.payable_balance', ['amount' => $formattedBalance], $locale),
            default => (string) __('templates.receivable_balance', ['amount' => $formattedBalance], $locale),
        };
        $message = (string) __('templates.'.$template, [
            'name' => $party->display_name,
            'purpose' => $record->title === $obligation->title ? $record->title : $record->title.' — '.$obligation->title,
            'amount' => $movement === null ? $formattedBalance : Money::display($movement->amount_minor, $movement->currency),
            'position' => $position,
            'due' => $due === null ? (string) __('templates.no_due_date', [], $locale) : $this->date($due, $locale),
            'date' => $movement === null ? '' : $this->date($movement->occurred_on, $locale),
            'share_url' => $shareUrl ?? '',
        ], $locale);

        $contact = $party->contacts->first(fn ($contact): bool => $contact->is_primary);
        $phone = $contact === null ? null : $this->whatsAppNumber((string) $contact->value, $profile->country_code);

        return [
            'templates' => $templates,
            'selected' => $template,
            'message' => $message,
            'whatsAppUrl' => $phone === null ? null : 'https://wa.me/'.$phone.'?text='.rawurlencode($message),
        ];
    }

    private function date(CarbonInterface $date, string $locale): string
    {
        $localized = $date->copy();
        $localized->locale($locale);

        return $localized->translatedFormat('d M Y');
    }

    private function whatsAppNumber(string $value, ?string $country): ?string
    {
        $trimmed = trim($value);
        if (preg_match('/^\+?[0-9\s().-]+$/D', $trimmed) !== 1) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', $trimmed) ?? '';
        if (! str_starts_with($trimmed, '+')) {
            if ($country !== 'MY' || preg_match('/^01[0-9]{8,9}$/D', $digits) !== 1) {
                return null;
            }
            $prefix = AddressCountry::query()->where('iso2', $country)->value('phone_code');
            if (! is_string($prefix) || preg_match('/^[1-9][0-9]{0,2}$/D', $prefix) !== 1) {
                return null;
            }

            $digits = $prefix.substr($digits, 1);
        }

        return preg_match('/^[1-9][0-9]{7,14}$/D', $digits) === 1 ? $digits : null;
    }
}
