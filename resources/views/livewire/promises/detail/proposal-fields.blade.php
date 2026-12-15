@if ($proposalKind === 'due_date_extension')
    <flux:input type="date" wire:model="proposalDueOn" :label="__('share.new_due_date')" required />
@elseif ($proposalKind === 'pause')
    <flux:input type="date" wire:model="proposalUntilOn" :label="__('share.pause_until')" />
@elseif ($proposalKind === 'partial_forgiveness')
    <flux:input wire:model="proposalAmount" :label="__('share.forgive_amount')" inputmode="decimal" required />
@elseif ($proposalKind === 'revised_instalments')
    <flux:input wire:model="proposalCount" :label="__('share.instalment_count')" inputmode="numeric" required />
    <flux:select wire:model="proposalFrequency" :label="__('share.instalment_frequency')">
        <flux:select.option value="weekly">{{ __('proposals.terms.weekly') }}</flux:select.option>
        <flux:select.option value="monthly">{{ __('proposals.terms.monthly') }}</flux:select.option>
    </flux:select>
    <flux:input type="date" wire:model="proposalFirstDueOn" :label="__('share.first_due_date')" required />
@elseif ($proposalKind === 'reduced_charge')
    <flux:select wire:model="proposalChargeMode" :label="__('proposals.charge.mode')">
        <flux:select.option value="none">{{ __('proposals.charge.mode_none') }}</flux:select.option>
        <flux:select.option value="manual">{{ __('proposals.charge.mode_manual') }}</flux:select.option>
        <flux:select.option value="auto_propose">{{ __('proposals.charge.mode_auto_propose') }}</flux:select.option>
        <flux:select.option value="auto_apply">{{ __('proposals.charge.mode_auto_apply') }}</flux:select.option>
    </flux:select>
    <flux:select wire:model="proposalChargeKind" :label="__('proposals.charge.kind_label')">
        <flux:select.option value="none">{{ __('proposals.charge.kind_values.none') }}</flux:select.option>
        <flux:select.option value="interest">{{ __('proposals.charge.kind_values.interest') }}</flux:select.option>
        <flux:select.option value="profit">{{ __('proposals.charge.kind_values.profit') }}</flux:select.option>
    </flux:select>
    <flux:input wire:model="proposalChargeRate" :label="__('proposals.charge.rate')" inputmode="decimal" />
    <flux:select wire:model="proposalChargeBasis" :label="__('proposals.charge.basis')">
        <flux:select.option value="">{{ __('proposals.terms.not_set') }}</flux:select.option>
        <flux:select.option value="flat">{{ __('proposals.charge.basis_flat') }}</flux:select.option>
        <flux:select.option value="reducing_simple">{{ __('proposals.charge.basis_reducing') }}</flux:select.option>
        <flux:select.option value="fixed_total">{{ __('proposals.charge.basis_fixed_total') }}</flux:select.option>
    </flux:select>
    <flux:select wire:model="proposalChargePeriod" :label="__('proposals.charge.period')">
        <flux:select.option value="">{{ __('proposals.terms.not_set') }}</flux:select.option>
        <flux:select.option value="daily">{{ __('proposals.charge.period_daily') }}</flux:select.option>
        <flux:select.option value="monthly">{{ __('proposals.charge.period_monthly') }}</flux:select.option>
        <flux:select.option value="yearly">{{ __('proposals.charge.period_yearly') }}</flux:select.option>
    </flux:select>
    <flux:input wire:model="proposalChargeGraceDays" :label="__('proposals.charge.grace_days')" inputmode="numeric" />
    <flux:input wire:model="proposalChargeCap" :label="__('proposals.charge.cap')" inputmode="decimal" />
    <flux:input wire:model="proposalChargeTotalPayable" :label="__('proposals.charge.total_payable')" inputmode="decimal" />
    <flux:select wire:model="proposalChargePenaltyKind" :label="__('proposals.charge.penalty_kind')">
        <flux:select.option value="none">{{ __('proposals.charge.kind_values.none') }}</flux:select.option>
        <flux:select.option value="fixed">{{ __('proposals.charge.penalty_fixed') }}</flux:select.option>
        <flux:select.option value="percent_of_overdue">{{ __('proposals.charge.penalty_percent') }}</flux:select.option>
    </flux:select>
    <flux:input wire:model="proposalChargePenaltyValue" :label="__('proposals.charge.penalty_value')" inputmode="decimal" />
    <flux:select wire:model="proposalChargeAllocationOrder" :label="__('proposals.charge.allocation_order')">
        <flux:select.option value="charges_first">{{ __('proposals.charge.allocation_charges_first') }}</flux:select.option>
        <flux:select.option value="principal_first">{{ __('proposals.charge.allocation_principal_first') }}</flux:select.option>
    </flux:select>
    <label class="flex items-center gap-2 text-sm">
        <input type="checkbox" wire:model="proposalChargeIsFormal" />
        {{ __('proposals.charge.is_formal') }}
    </label>
    <label class="flex items-center gap-2 text-sm">
        <input type="checkbox" wire:model="proposalChargeFixedUpfront" />
        {{ __('proposals.charge.fixed_upfront') }}
    </label>
@elseif ($proposalKind === 'alternate_settlement')
    <flux:select wire:model="proposalOtherObligationId" :label="__('proposals.alternate_other')" required>
        <flux:select.option value="">{{ __('proposals.terms.not_set') }}</flux:select.option>
        @foreach ($proposalCandidates as $candidate)
            <flux:select.option value="{{ $candidate->getKey() }}">{{ $candidate->record->title }} · {{ __('promises.directions.'.$candidate->direction->value) }} · {{ $candidate->moneySubject?->currency }}</flux:select.option>
        @endforeach
    </flux:select>
    <flux:input wire:model="proposalAmount" :label="__('proposals.alternate_amount')" inputmode="decimal" required />
@elseif ($proposalKind === 'tri_party_settlement')
    <flux:select wire:model="proposalSettlementFromId" :label="__('proposals.settlement_from')" required>
        <flux:select.option value="">{{ __('proposals.terms.not_set') }}</flux:select.option>
        @foreach ($proposalCandidates as $candidate)
            <flux:select.option value="{{ $candidate->getKey() }}">{{ $candidate->record->title }} · {{ __('promises.directions.'.$candidate->direction->value) }} · {{ $candidate->moneySubject?->currency }}</flux:select.option>
        @endforeach
    </flux:select>
    <flux:select wire:model="proposalSettlementToId" :label="__('proposals.settlement_to')" required>
        <flux:select.option value="">{{ __('proposals.terms.not_set') }}</flux:select.option>
        @foreach ($proposalCandidates as $candidate)
            <flux:select.option value="{{ $candidate->getKey() }}">{{ $candidate->record->title }} · {{ __('promises.directions.'.$candidate->direction->value) }} · {{ $candidate->moneySubject?->currency }}</flux:select.option>
        @endforeach
    </flux:select>
    <flux:input wire:model="proposalSettlementAmount" :label="__('proposals.alternate_amount')" inputmode="decimal" required />
@endif
