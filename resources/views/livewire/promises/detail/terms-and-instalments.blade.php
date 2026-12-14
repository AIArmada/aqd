@if ($chargeObligation instanceof \App\Features\PromiseTracker\Models\Obligation)
    <section class="app-card space-y-5 rounded-2xl p-5 sm:p-7">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
            <flux:heading size="lg">{{ __('promises.instalments') }}</flux:heading>
            <flux:text class="mt-1">{{ __('promises.schedule_against_balance', ['currency' => $chargeObligation->moneySubject->currency]) }}</flux:text>
            </div>
            @if ($chargeObligation->due_on)
                <flux:text class="text-sm">{{ __('promises.final_due', ['date' => $chargeObligation->due_on->format('d M Y')]) }}@if ($hijriDueDates[$chargeObligation->getKey()] ?? null) · {{ $hijriDueDates[$chargeObligation->getKey()] }} {{ __('promises.hijri_suffix') }}@endif</flux:text>
            @endif
        </div>
        @if ($instalments->isNotEmpty())
            <div>
                <div class="flex justify-between text-sm"><span>{{ __('promises.total_paid') }}</span><span>{{ \App\Features\PromiseTracker\Domain\Money\Money::display($instalmentPaid, $chargeObligation->moneySubject->currency) }} / {{ \App\Features\PromiseTracker\Domain\Money\Money::display($instalmentTotal, $chargeObligation->moneySubject->currency) }}</span></div>
                <div class="mt-2 h-2 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-700">
                    <div class="h-full rounded-full bg-emerald-600" style="width: {{ $instalmentTotal > 0 ? min(100, ($instalmentPaid / $instalmentTotal) * 100) : 0 }}%"></div>
                </div>
            </div>
            <div class="space-y-2">
                @foreach ($instalments as $instalment)
                    @php($instalmentStatus = $instalment->status($profile->timezone))
                    @php($isNextInstalment = $instalment->paid_minor < $instalment->amount_minor && $instalments->first(fn ($item) => $item->paid_minor < $item->amount_minor)?->id === $instalment->id)
                    <div wire:key="instalment-{{ $instalment->id }}" class="rounded-xl border px-3 py-3 {{ $isNextInstalment ? 'border-emerald-300 bg-emerald-50 dark:border-emerald-800 dark:bg-emerald-950/30' : 'border-zinc-200 dark:border-zinc-700' }}">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="font-medium">#{{ $instalment->sequence }} · {{ $instalment->due_on->format('d M Y') }}{{ $isNextInstalment ? ' · '.__('promises.next') : '' }}</div>
                            <x-status-badge :tone="match ($instalmentStatus) { \App\Features\PromiseTracker\Domain\Enums\InstalmentStatus::Settled => 'success', \App\Features\PromiseTracker\Domain\Enums\InstalmentStatus::Overdue => 'danger', default => 'info' }" :label="__('promises.instalment_statuses.'.$instalmentStatus->value)" />
                        </div>
                        <div class="mt-1 text-sm text-zinc-600 dark:text-zinc-300">{{ __('promises.paid_of', ['paid' => \App\Features\PromiseTracker\Domain\Money\Money::display($instalment->paid_minor, $instalment->currency), 'amount' => \App\Features\PromiseTracker\Domain\Money\Money::display($instalment->amount_minor, $instalment->currency)]) }}</div>
                    </div>
                @endforeach
            </div>
        @endif
        @can('update', $record)
            @if ($instalments->isEmpty() && $chargeObligation->status === \App\Features\PromiseTracker\Domain\Enums\ObligationStatus::Open)
                <form wire:submit="generateInstalments" class="grid gap-3 border-t border-zinc-200/80 pt-5 sm:grid-cols-2 dark:border-zinc-700/80">
                    <flux:input wire:model="instalmentCount" type="number" min="1" max="600" :label="__('promises.number_of_instalments')" required />
                    <flux:select wire:model="instalmentFrequency" :label="__('promises.frequency')">
                        <flux:select.option value="weekly">{{ __('promises.weekly') }}</flux:select.option>
                        <flux:select.option value="monthly">{{ __('promises.monthly') }}</flux:select.option>
                    </flux:select>
                    <flux:input wire:model="instalmentFirstDueOn" type="date" :label="__('promises.first_due_date')" :description="__('promises.first_due_description')" />
                    <flux:input wire:model="instalmentPayDayOfMonth" type="number" min="1" max="28" :label="__('promises.pay_day_of_month')" :description="__('promises.pay_day_description')" />
                    @error('schedule')<flux:text class="text-red-700 sm:col-span-2">{{ $message }}</flux:text>@enderror
                    @error('count')<flux:text class="text-red-700 sm:col-span-2">{{ $message }}</flux:text>@enderror
                    @error('firstDueOn')<flux:text class="text-red-700 sm:col-span-2">{{ $message }}</flux:text>@enderror
                    <div class="sm:col-span-2 sm:flex sm:justify-end"><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.generate_schedule') }}</flux:button></div>
                </form>
            @elseif ($canRegenerateInstalments)
                <form wire:submit="regenerateInstalments" class="grid gap-3 border-t border-zinc-200/80 pt-5 sm:grid-cols-2 dark:border-zinc-700/80">
                    <flux:input wire:model="instalmentCount" type="number" min="1" max="600" :label="__('promises.number_of_instalments')" required />
                    <flux:select wire:model="instalmentFrequency" :label="__('promises.frequency')">
                        <flux:select.option value="weekly">{{ __('promises.weekly') }}</flux:select.option>
                        <flux:select.option value="monthly">{{ __('promises.monthly') }}</flux:select.option>
                    </flux:select>
                    <flux:input wire:model="instalmentFirstDueOn" type="date" :label="__('promises.first_due_date')" :description="__('promises.first_due_description')" />
                    <flux:input wire:model="instalmentPayDayOfMonth" type="number" min="1" max="28" :label="__('promises.pay_day_of_month')" :description="__('promises.pay_day_description')" />
                    @error('schedule')<flux:text class="text-red-700 sm:col-span-2">{{ $message }}</flux:text>@enderror
                    @error('count')<flux:text class="text-red-700 sm:col-span-2">{{ $message }}</flux:text>@enderror
                    @error('firstDueOn')<flux:text class="text-red-700 sm:col-span-2">{{ $message }}</flux:text>@enderror
                    <div class="sm:col-span-2 sm:flex sm:justify-end"><flux:button type="submit" variant="ghost" wire:loading.attr="disabled">{{ __('promises.regenerate_schedule') }}</flux:button></div>
                </form>
            @endif
        @endcan
    </section>

    <section class="app-card space-y-6 rounded-2xl p-5 sm:p-7">
        <div>
            <flux:heading size="lg">{{ __('promises.charge_terms') }}</flux:heading>
            <flux:text class="mt-1">{{ __('promises.charge_terms_intro') }}</flux:text>
        </div>

        @if ($chargeTerms)
            <dl class="grid gap-3 rounded-xl bg-zinc-50 p-4 text-sm sm:grid-cols-3 dark:bg-zinc-900">
                <div><dt class="text-zinc-500">{{ __('promises.mode') }}</dt><dd class="font-medium">{{ __('promises.charge_mode_values.'.$chargeTerms->mode) }}</dd></div>
                <div><dt class="text-zinc-500">{{ __('promises.kind') }}</dt><dd class="font-medium">{{ $profile->interest_free_mode && $chargeTerms->kind === 'interest' ? __('charges.guard.interest_blocked') : __('promises.charge_kind_values.'.$chargeTerms->kind) }}</dd></div>
                <div><dt class="text-zinc-500">{{ __('promises.rate') }}</dt><dd class="font-medium">{{ $chargeTermsGuardedAccrual ? ($chargeTerms->kind === 'interest' ? __('charges.guard.interest_blocked') : __('charges.guard.non_fixed_profit_blocked')) : ($chargeTerms->rate === null ? '—' : rtrim(rtrim((string) $chargeTerms->rate, '0'), '.')) }}</dd></div>
                <div><dt class="text-zinc-500">{{ __('promises.basis_period') }}</dt><dd class="font-medium">{{ $chargeTermsGuardedAccrual ? ($chargeTerms->kind === 'interest' ? __('charges.guard.interest_blocked') : __('charges.guard.non_fixed_profit_blocked')) : ($chargeTerms->basis ? ($chargeTerms->basis === 'fixed_total' ? __('charges.fixed_total.label') : __('promises.charge_basis_values.'.$chargeTerms->basis)) : '—').' · '.($chargeTerms->period ? __('promises.charge_period_values.'.$chargeTerms->period) : '—') }}</dd></div>
                <div><dt class="text-zinc-500">{{ __('promises.lifetime_cap') }}</dt><dd class="font-medium">{{ $chargeTerms->cap_minor === null ? __('app.none') : \App\Features\PromiseTracker\Domain\Money\Money::display((int) $chargeTerms->cap_minor, (string) $chargeObligation->moneySubject->currency) }}</dd></div>
                <div><dt class="text-zinc-500">{{ __('promises.allocation') }}</dt><dd class="font-medium">{{ __('promises.allocation_values.'.$chargeTerms->allocation_order) }}</dd></div>
                <div><dt class="text-zinc-500">{{ __('promises.terms_attestation') }}</dt><dd class="font-medium">{{ $chargeTermsAttested ? __('promises.attested') : __('promises.not_attested') }}</dd></div>
                @if ($chargeTerms->basis === 'fixed_total')
                    <div><dt class="text-zinc-500">{{ __('charges.fixed_total.label') }}</dt><dd class="font-medium">{{ $chargeTerms->fixed_total_agreed_upfront_at ? __('app.yes') : __('app.no') }}</dd></div>
                @endif
                @if ($chargeTerms->is_formal)
                    <div><dt class="text-zinc-500">{{ __('promises.formal_promise') }}</dt><dd class="font-medium">{{ __('app.yes') }}</dd></div>
                @endif
                @if ($chargeTermsGuardedAccrual || $chargeTermsGuardedPenalty)
                    <div class="sm:col-span-3 space-y-1"><dd class="font-medium text-amber-800 dark:text-amber-300">{{ __('promises.some_terms_blocked') }}</dd>@if ($chargeTermsGuardedPenalty)<dd class="font-medium text-amber-800 dark:text-amber-300">{{ __('charges.guard.percentage_penalty_blocked') }}</dd>@endif</div>
                @endif
            </dl>
        @else
            <flux:text class="rounded-xl bg-zinc-50 p-4 dark:bg-zinc-900">{{ __('promises.no_charge_terms') }}</flux:text>
        @endif

        @can('update', $record)
            @if ($profile->interest_free_mode)
                <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-100">
                    <div class="font-semibold">{{ __('charges.guard.label') }}</div>
                    <div class="mt-1">{{ __('charges.guard.disclaimer') }}</div>
                </div>
            @endif

            <form wire:submit="saveChargeTerms" class="space-y-4 border-t border-zinc-200/80 pt-5 dark:border-zinc-700/80">
                <input type="hidden" wire:model="chargeCurrency" />
                <div class="grid gap-3 sm:grid-cols-3">
                    <flux:select wire:model.live="chargeMode" :label="__('promises.mode')">
                        <option value="none">{{ __('promises.charge_mode_values.none') }}</option>
                        <option value="manual">{{ __('promises.charge_mode_values.manual') }}</option>
                        <option value="auto_propose">{{ __('promises.charge_mode_values.auto_propose') }}</option>
                        <option value="auto_apply">{{ __('promises.charge_mode_values.auto_apply') }}</option>
                    </flux:select>
                    <flux:select wire:model.live="chargeKind" :label="__('promises.kind')">
                        <option value="none">{{ __('promises.charge_kind_values.none') }}</option>
                        @unless ($profile->interest_free_mode)
                            <option value="interest">{{ __('promises.charge_kind_values.interest') }}</option>
                        @endunless
                        <option value="profit">{{ __('promises.charge_kind_values.profit') }}</option>
                    </flux:select>
                    <flux:select wire:model.live="chargeBasis" :label="__('promises.basis_period')">
                        <option value="">{{ __('promises.choose_basis') }}</option>
                        @if (! $profile->interest_free_mode || $chargeKind !== 'profit')
                            <option value="flat">{{ __('promises.flat') }}</option>
                            <option value="reducing_simple">{{ __('promises.reducing_simple') }}</option>
                        @endif
                        <option value="fixed_total">{{ __('charges.fixed_total.label') }}</option>
                    </flux:select>
                </div>
                <div class="grid gap-3 sm:grid-cols-3">
                    @if ($chargeKind !== 'none' && $chargeBasis !== 'fixed_total')
                        <flux:input wire:model.live="chargeRate" :label="__('promises.rate_per_period')" placeholder="0.015" :description="__('promises.rate_example')" />
                    @endif
                    <flux:select wire:model.live="chargePeriod" :label="__('promises.period')">
                        <option value="daily">{{ __('promises.daily') }}</option>
                        <option value="monthly">{{ __('promises.monthly') }}</option>
                        <option value="yearly">{{ __('promises.yearly') }}</option>
                    </flux:select>
                    <flux:input wire:model="chargeGraceDays" type="number" min="0" :label="__('promises.grace_days')" />
                    <flux:input wire:model.live="chargeCap" :label="__('promises.lifetime_cap')" :placeholder="__('promises.optional')" inputmode="decimal" :description="__('promises.amount_in', ['currency' => $chargeCurrency])" />
                    @if ($chargeBasis === 'fixed_total')
                        <flux:input wire:model.live="chargeTotalPayable" :label="__('charges.fixed_total.total_payable')" placeholder="0.00" inputmode="decimal" :description="__('promises.total_payable_description', ['currency' => $chargeCurrency])" />
                    @endif
                </div>
                @if ($chargeBasis === 'fixed_total')
                    <label class="flex items-center gap-3 text-sm">
                        <input wire:model="fixedTotalAgreedUpfront" type="checkbox" class="rounded border-zinc-300 text-emerald-600" />
                        {{ __('charges.fixed_total.agreed_upfront') }}
                    </label>
                    @error('fixedTotalAgreedUpfront')<flux:text class="text-red-700">{{ $message }}</flux:text>@enderror
                @endif
                <div class="grid gap-3 sm:grid-cols-3">
                    <flux:select wire:model.live="chargePenaltyKind" :label="__('promises.penalty')">
                        <option value="none">{{ __('promises.penalty_values.none') }}</option>
                        <option value="fixed">{{ __('promises.penalty_values.fixed') }}</option>
                        @unless ($profile->interest_free_mode)
                            <option value="percent_of_overdue">{{ __('promises.penalty_values.percent_of_overdue') }}</option>
                        @endunless
                    </flux:select>
                    @if ($chargePenaltyKind !== 'none')
                        <flux:input wire:model="chargePenaltyValue" :label="__('promises.penalty_value')" :placeholder="__('promises.amount_or_bps')" />
                    @endif
                    <flux:select wire:model="chargeAllocationOrder" :label="__('promises.payment_allocation')">
                        <option value="charges_first">{{ __('promises.allocation_values.charges_first') }}</option>
                        <option value="principal_first">{{ __('promises.allocation_values.principal_first') }}</option>
                    </flux:select>
                </div>
                <div class="flex flex-wrap gap-5 text-sm">
                    <label class="flex items-center gap-3"><input wire:model="chargeIsFormal" type="checkbox" class="rounded border-zinc-300 text-emerald-600" /> {{ __('promises.formal_promise_description') }}</label>
                </div>
                @foreach (['chargeTerms', 'kind', 'basis', 'period', 'rate', 'cap', 'totalPayable', 'penaltyKind', 'penaltyValue', 'currency'] as $chargeError)
                    @error($chargeError)<flux:text class="text-red-700">{{ $message }}</flux:text>@enderror
                @endforeach
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <flux:text class="text-xs text-zinc-500">{{ __('promises.promise_currency', ['currency' => $chargeCurrency]) }}</flux:text>
                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.save_charge_terms') }}</flux:button>
                </div>
            </form>
        @endcan

        @if ($chargePreview)
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="font-semibold">{{ __('promises.estimated_next_periods') }}</div>
                <div class="mt-1 text-xs text-zinc-500">{{ __('promises.estimate_assumptions') }}</div>
                <div class="mt-3 space-y-2">
                    @foreach ($chargePreview as $preview)
                        <div wire:key="preview-{{ $loop->index }}" class="flex flex-wrap justify-between gap-2 text-sm">
                            <span>{{ \Illuminate\Support\Carbon::parse($preview['period_start'])->format('d M Y') }} – {{ \Illuminate\Support\Carbon::parse($preview['period_end'])->format('d M Y') }}</span>
                            <span class="font-medium">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($preview['amount_minor'], $preview['currency']) }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif

        @can('update', $record)
            @if (in_array($chargeTerms?->mode, ['auto_propose', 'auto_apply'], true))
                <flux:button wire:click="generateChargesNow" variant="ghost" wire:loading.attr="disabled">{{ __('promises.generate_now') }}</flux:button>
            @endif
        @endcan

        @if ($proposedCharges->isNotEmpty())
            <div class="border-t border-zinc-200/80 pt-5 dark:border-zinc-700/80">
                <flux:heading size="sm">{{ __('promises.proposed_charges') }}</flux:heading>
                <flux:text class="mt-1">{{ __('promises.proposed_no_balance') }}</flux:text>
                <div class="mt-3 space-y-2">
                    @foreach ($proposedCharges as $proposedCharge)
                        <div wire:key="proposed-charge-{{ $proposedCharge->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-zinc-200 px-3 py-3 text-sm dark:border-zinc-700">
                            <div>
                                <div class="font-medium">{{ __('promises.money_entries.'.$proposedCharge->entry->value) }} · {{ \App\Features\PromiseTracker\Domain\Money\Money::display($proposedCharge->amount_minor, $proposedCharge->currency) }}</div>
                                <div class="text-xs text-zinc-500">{{ __('promises.proposed_not_included', ['date' => $proposedCharge->occurred_on->format('d M Y')]) }}</div>
                            </div>
                            @can('update', $record)
                                <div class="flex gap-3">
                                    <button type="button" wire:click="confirmProposedCharge('{{ $proposedCharge->id }}')" wire:loading.attr="disabled" class="font-semibold text-emerald-700 hover:underline">{{ __('promises.confirm') }}</button>
                                    <button type="button" wire:click="dismissProposedCharge('{{ $proposedCharge->id }}')" wire:confirm="{{ __('promises.dismiss_charge_confirm') }}" wire:loading.attr="disabled" class="font-semibold text-red-700 hover:underline">{{ __('promises.dismiss') }}</button>
                                </div>
                            @endcan
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </section>

    @can('update', $record)
        <section class="app-card space-y-4 rounded-2xl p-5 sm:p-7">
            <div>
                <flux:heading size="lg">{{ __('promises.add_charge') }}</flux:heading>
                <flux:text class="mt-1">{{ __('promises.record_fixed_charge', ['currency' => $chargeCurrency]) }}</flux:text>
            </div>
            <form wire:submit="recordManualCharge" class="grid gap-3 sm:grid-cols-4 sm:items-end">
                <flux:select wire:model="manualChargeEntry" :label="__('promises.entry')">
                    @unless ($profile->interest_free_mode)
                        <option value="interest_charge">{{ __('promises.interest_charge') }}</option>
                    @endunless
                    <option value="profit_charge">{{ __('promises.profit_charge') }}</option>
                    <option value="fee">{{ __('promises.fee') }}</option>
                    <option value="penalty">{{ __('promises.penalty') }}</option>
                </flux:select>
                <flux:input wire:model="manualChargeAmount" :label="__('promises.amount')" inputmode="decimal" placeholder="0.00" />
                <flux:input wire:model="manualChargeOccurredOn" type="date" :label="__('promises.date')" />
                <flux:input wire:model="manualChargeNote" :label="__('promises.note')" :placeholder="__('promises.optional_note')" />
                <div class="sm:col-span-4 sm:flex sm:justify-end"><flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('promises.record_charge') }}</flux:button></div>
                @foreach (['manualChargeEntry', 'manualChargeAmount', 'manualChargeOccurredOn', 'manualChargeNote', 'entry'] as $chargeError)
                    @error($chargeError)<flux:text class="text-red-700 sm:col-span-4">{{ $message }}</flux:text>@enderror
                @endforeach
            </form>
        </section>
    @endcan
@endif
