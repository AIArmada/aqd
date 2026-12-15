<?php

declare(strict_types=1);

namespace App\Features\PromiseTracker\Domain\Obligations;

use App\Features\PromiseTracker\Domain\Enums\ObligationKind;
use App\Features\PromiseTracker\Domain\Enums\RecurrenceFrequency;
use App\Features\PromiseTracker\Domain\Enums\ShareMode;
use App\Features\PromiseTracker\Domain\Enums\SubjectType;

/**
 * Named starting points for common obligations.
 *
 * Templates only fill in fields the caller leaves blank: party, direction
 * and amounts always come from explicit input. Suggested charge terms and
 * reminder offsets are returned for the caller to apply through the normal
 * actions; creating from a template never writes them by itself. Non-money
 * templates reuse the quantity/commitment primitives and never invent a
 * monetary amount.
 */
final class ObligationTemplates
{
    /**
     * @return array<string, array{
     *     label: string,
     *     kind: ObligationKind,
     *     subject_type: SubjectType,
     *     purpose: string,
     *     recurrence_frequency: RecurrenceFrequency|null,
     *     recurrence_interval: int,
     *     share_mode: ShareMode,
     *     suggested_charge_terms: array<string, mixed>,
     *     suggested_reminder_days_before: list<int>,
     * }>
     */
    public static function all(): array
    {
        return [
            'rent' => [
                'label' => 'promises.obligation_template_rent',
                'kind' => ObligationKind::Recurring,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Rent',
                'recurrence_frequency' => RecurrenceFrequency::Monthly,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Percentage,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [7, 1],
            ],
            'loan' => [
                'label' => 'promises.obligation_template_loan',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Loan repayment',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Percentage,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [7, 1],
            ],
            'shared_expenses' => [
                'label' => 'promises.obligation_template_shared_expenses',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Shared expenses',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Percentage,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [3],
            ],
            'recurring_allowance' => [
                'label' => 'promises.obligation_template_recurring_allowance',
                'kind' => ObligationKind::Recurring,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Recurring allowance',
                'recurrence_frequency' => RecurrenceFrequency::Monthly,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [7, 1],
            ],
            'dues' => [
                'label' => 'promises.obligation_template_dues',
                'kind' => ObligationKind::Recurring,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Membership dues',
                'recurrence_frequency' => RecurrenceFrequency::Monthly,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [7, 1],
            ],
            'refund' => [
                'label' => 'promises.obligation_template_refund',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Refund',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [7],
            ],
            'reimbursement' => [
                'label' => 'promises.obligation_template_reimbursement',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Reimbursement',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [7],
            ],
            'entrusted_money' => [
                'label' => 'promises.obligation_template_entrusted_money',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Entrusted money',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [7],
            ],
            'deposit' => [
                'label' => 'promises.obligation_template_deposit',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Deposit record',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [],
            ],
            'guarantee' => [
                'label' => 'promises.obligation_template_guarantee',
                'kind' => ObligationKind::Contingent,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Guarantee',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [],
            ],
            'maintenance' => [
                'label' => 'promises.obligation_template_maintenance',
                'kind' => ObligationKind::Conditional,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Maintenance',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [3],
            ],
            'milestone' => [
                'label' => 'promises.obligation_template_milestone',
                'kind' => ObligationKind::Conditional,
                'subject_type' => SubjectType::Money,
                'purpose' => 'Milestone payment',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [3],
            ],
            'item_borrowed' => [
                'label' => 'promises.obligation_template_item_borrowed',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Quantity,
                'purpose' => 'Item borrowed',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [3, 1],
            ],
            'entrusted_property' => [
                'label' => 'promises.obligation_template_entrusted_property',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Quantity,
                'purpose' => 'Entrusted property',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [7],
            ],
            'work' => [
                'label' => 'promises.obligation_template_work',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Commitment,
                'purpose' => 'Work commitment',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [3],
            ],
            'religious_obligation' => [
                'label' => 'promises.obligation_template_religious_obligation',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Commitment,
                'purpose' => 'Religious obligation',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [],
            ],
            'self_commitment' => [
                'label' => 'promises.obligation_template_self_commitment',
                'kind' => ObligationKind::Fixed,
                'subject_type' => SubjectType::Commitment,
                'purpose' => 'Personal commitment',
                'recurrence_frequency' => null,
                'recurrence_interval' => 1,
                'share_mode' => ShareMode::Fixed,
                'suggested_charge_terms' => [],
                'suggested_reminder_days_before' => [1],
            ],
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /** @return array{label: string, kind: ObligationKind, subject_type: SubjectType, purpose: string, recurrence_frequency: RecurrenceFrequency|null, recurrence_interval: int, share_mode: ShareMode, suggested_charge_terms: array<string, mixed>, suggested_reminder_days_before: list<int>}|null */
    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }

    /**
     * Fill template defaults into raw create input. Explicit input always wins.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function applyToInput(string $key, array $input): array
    {
        $template = self::find($key);
        if ($template === null) {
            return $input;
        }

        $input['kind'] ??= $template['kind']->value;
        $input['subjectType'] ??= $template['subject_type']->value;
        $input['purpose'] ??= $template['purpose'];

        if ($template['recurrence_frequency'] !== null) {
            $input['recurrenceFrequency'] ??= $template['recurrence_frequency']->value;
            $input['recurrenceInterval'] ??= $template['recurrence_interval'];
        }

        return $input;
    }
}
