<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Queries;

use App\Features\PromiseTracker\Actions\Exports\ReadSnapshot;
use App\Features\PromiseTracker\Domain\Enums\MovementStatus;
use App\Features\PromiseTracker\Domain\Money\Money;
use App\Features\PromiseTracker\Models\MoneyMovement;
use App\Features\PromiseTracker\Models\Obligation;
use App\Features\PromiseTracker\Models\Party;
use App\Features\PromiseTracker\Models\Record;
use App\Features\PromiseTracker\Models\RecordShare;
use App\Features\PromiseTracker\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

final readonly class PartyStatementPdf
{
    private const int MAX_LINES = 4000;

    private const int LINES_PER_PAGE = 46;

    public function __construct(
        private RecordVisibilityQuery $visibility,
        private PartyExposure $exposure,
        private AttachmentVisibilityQuery $attachments,
        private MoneyBalanceQuery $moneyBalanceQuery,
    ) {}

    public function render(Party $party, User $viewer): string
    {
        $lines = app(ReadSnapshot::class)->run(fn (): array => $this->lines($party, $viewer));

        $current = Party::query()->whereKey($party->getKey())->firstOrFail();
        Gate::forUser($viewer)->authorize('view', $current);

        return $this->pdf($lines);
    }

    /** @return list<string> */
    private function lines(Party $party, User $viewer): array
    {
        Gate::forUser($viewer)->authorize('view', $party);
        $party->loadMissing('profile');
        $recordsQuery = $this->visibility->forParty($party, $viewer);
        $recordIds = array_values((clone $recordsQuery)->pluck('records.id')->map(static fn (mixed $id): string => (string) $id)->all());
        $records = $this->visibility->withinIds($recordsQuery, $recordIds)->with(['partyLinks.party', 'obligations.moneySubject', 'obligations.chargeTerms'])->limit(self::MAX_LINES)->get();

        $lines = [
            'iPromise relationship statement',
            'Party: '.$party->display_name,
            'Generated: '.now()->toIso8601String(),
            'Proposed (unconfirmed) movements are excluded.',
            '',
        ];

        $exposure = $this->exposure->forParty($party, $viewer, $recordIds);
        foreach (['to_pay' => 'To pay', 'to_receive' => 'To receive'] as $bucket => $label) {
            foreach ($exposure[$bucket] as $currency => $amount) {
                $lines[] = $label.': '.Money::display((int) $amount, (string) $currency);
            }
        }
        $lines[] = '';

        $obligations = Obligation::query()->whereIn('record_id', $recordIds)->with(['moneySubject', 'chargeTerms'])->limit(self::MAX_LINES)->get();
        $balances = $this->moneyBalanceQuery->forObligations(array_values($obligations->map(static fn (Obligation $item): string => (string) $item->getKey())->all()));
        $movements = MoneyMovement::query()
            ->whereIn('obligation_id', $obligations->modelKeys())
            ->whereIn('status', [MovementStatus::Confirmed->value, MovementStatus::Voided->value])
            ->orderBy('occurred_on')
            ->orderBy('id')
            ->limit(self::MAX_LINES)
            ->get()
            ->groupBy('obligation_id');
        $acknowledgements = RecordShare::query()
            ->whereIn('record_id', $recordIds)
            ->whereNotNull('acknowledged_at')
            ->orderBy('acknowledged_at')
            ->limit(self::MAX_LINES)
            ->get()
            ->groupBy('record_id');
        $evidence = $this->attachments->forRecords($party->profile, Record::query()->whereIn('records.id', $recordIds)->select('records.id'))
            ->limit(self::MAX_LINES)
            ->get()
            ->groupBy('attachable_id');

        foreach ($records as $record) {
            $lines[] = 'Promise: '.$record->title.($record->is_archived ? ' (archived)' : '');
            foreach ($record->partyLinks as $link) {
                $linkedParty = $link->party;
                $lines[] = '  Party: '.($linkedParty === null ? '' : $linkedParty->display_name).' ('.$link->role->value.')';
            }
            foreach ($acknowledgements->get($record->getKey(), collect()) as $share) {
                $lines[] = '  Acknowledged by '.(string) $share->acknowledged_name.' on '.$share->acknowledged_at?->toDateString().' (terms hash '.Str::substr((string) $share->acknowledged_hash, 0, 12).'...)';
            }
            foreach ($record->obligations as $obligation) {
                $currencyValue = $obligation->moneySubject()->value('currency');
                $currency = is_string($currencyValue) && $currencyValue !== '' ? $currencyValue : '-';
                $lines[] = '  Obligation: '.$obligation->title.' ['.$obligation->direction->value.'/'.$obligation->status->value.'] due '.($obligation->due_on?->toDateString() ?? 'not set').' currency '.$currency;
                $balance = $balances[(string) $obligation->getKey()][$currency] ?? 0;
                $lines[] = '    Balance: '.Money::display(abs((int) $balance), $currency === '-' ? 'MYR' : $currency);
                if ($obligation->chargeTerms !== null) {
                    $lines[] = '    Charges: '.$obligation->chargeTerms->mode.'/'.$obligation->chargeTerms->kind.($obligation->chargeTerms->rate !== null ? ' rate '.$obligation->chargeTerms->rate : '');
                }
                foreach ($movements->get($obligation->getKey(), collect()) as $movement) {
                    $lines[] = '    '.($movement->status === MovementStatus::Voided ? '[voided correction] ' : '').$movement->occurred_on->toDateString().' '.$movement->entry->value.' '.Money::display($movement->amount_minor, $movement->currency).($movement->void_reason !== null ? ' ('.$movement->void_reason.')' : '');
                }
                foreach ($evidence->get($obligation->getKey(), collect()) as $file) {
                    $lines[] = '    Evidence: '.$file->category->value.' ('.$file->provenance->value.') '.$file->created_at->format('d M Y');
                }
                if (count($lines) > self::MAX_LINES) {
                    $lines[] = '... statement truncated for size; use the portable export for the full record.';

                    return $lines;
                }
            }
            $lines[] = '';
        }

        return $lines;
    }

    /** @param list<string> $lines */
    private function pdf(array $lines): string
    {
        $wrapped = [];
        foreach ($lines as $line) {
            foreach (explode("\n", wordwrap($line, 95, "\n", true)) as $part) {
                $wrapped[] = $part;
            }
        }
        $pages = array_chunk($wrapped, self::LINES_PER_PAGE);
        if ($pages === []) {
            $pages = [[]];
        }

        $objects = [];
        $fontId = 3;
        $pageIds = [];
        $contentIds = [];
        $nextId = 4;
        foreach ($pages as $pageLines) {
            $pageIds[] = $nextId;
            $contentIds[] = $nextId + 1;
            $nextId += 2;
        }

        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', array_map(static fn (int $id): string => $id.' 0 R', $pageIds)).'] /Count '.count($pageIds).' >>';
        $objects[$fontId] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';

        foreach ($pages as $index => $pageLines) {
            $stream = "BT /F1 10 Tf 14 TL 50 800 Td\n";
            foreach ($pageLines as $line) {
                $stream .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $this->latin1($line)).") Tj T*\n";
            }
            $stream .= 'ET';
            $objects[$contentIds[$index]] = '<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream";
            $objects[$pageIds[$index]] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents '.$contentIds[$index].' 0 R /Resources << /Font << /F1 '.$fontId.' 0 R >> >> >>';
        }

        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $object) {
            $offsets[$id] = strlen($pdf);
            $pdf .= $id." 0 obj\n".$object."\nendobj\n";
        }
        $xref = strlen($pdf);
        $maxId = max(array_keys($objects));
        $pdf .= "xref\n0 ".($maxId + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($id = 1; $id <= $maxId; $id++) {
            $pdf .= str_pad((string) ($offsets[$id] ?? 0), 10, '0', STR_PAD_LEFT)." 00000 n \n";
        }
        $pdf .= "trailer\n<< /Size ".($maxId + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF";

        return $pdf;
    }

    private function latin1(string $value): string
    {
        $converted = iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $value);

        return $converted === false ? mb_convert_encoding($value, 'Windows-1252', 'UTF-8') : $converted;
    }
}
