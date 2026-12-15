<x-layouts::auth :title="__('share.title')">
    <main class="mx-auto flex w-full max-w-2xl flex-col gap-5 px-4 py-8">
        <div class="app-card rounded-2xl p-6 sm:p-8">
            <div class="app-eyebrow">{{ __('share.shared_promise') }}</div>
            <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-950 dark:text-white">{{ $record['title'] }}</h1>
            <div class="mt-4 flex flex-wrap gap-2">
                @foreach ($record['obligations'] as $obligation)
                    <span class="rounded-full bg-zinc-100 px-3 py-1 text-xs font-medium text-zinc-700 dark:bg-zinc-800 dark:text-zinc-200">{{ $obligation['direction'] }} · {{ $obligation['status'] }}</span>
                @endforeach
            </div>

            @if (session('share-message'))
                <div class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('share-message') }}</div>
            @endif

            @if ($share['disputed_at'] && !$share['disputed_resolved_at'])
                <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ __('share.disputed_by', ['name' => $share['disputed_name']]) }}</div>
            @elseif ($share['disputed_resolved_at'])
                <div class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">{{ __('share.dispute_resolved_banner') }}</div>
            @endif
            @if ($share['acknowledged_at'] && $acknowledgement_current)
                <div class="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">{{ __('share.acknowledged_by', ['name' => $share['acknowledged_name']]) }}</div>
            @elseif ($share['acknowledged_at'])
                <div class="mt-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ __('share.agreement_changed') }}</div>
            @endif
            @if ($recipient['name'])
                <p class="mt-3 text-sm text-zinc-500">{{ __('share.addressed_to', ['name' => $recipient['name']]) }}</p>
            @endif
            @if ($share['verification_level']->value === 'verified')
                <p class="mt-1 text-sm text-zinc-500">{{ __('share.identity_email_confirmed', ['name' => $recipient['name'] ?? '']) }}</p>
            @else
                <p class="mt-1 text-sm text-zinc-500">{{ __('share.identity_claimed', ['name' => $recipient['name'] ?? '']) }} · {{ __('share.identity_unverified') }}</p>
            @endif
        </div>

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.agreement_details') }}</h2>
            <p class="mt-2 text-sm">{{ __('share.recording_profile') }}: {{ $agreement['profile_name'] }}</p>
            @foreach ($agreement['parties'] as $participant)
                <p class="mt-1 text-sm">{{ $participant['name'] }} · {{ __('share.party_roles.'.$participant['role']) }}</p>
            @endforeach
            @foreach ($agreement['obligations'] as $part)
                <div class="mt-4 border-t border-zinc-200 pt-3 text-sm dark:border-zinc-700">
                    <div class="font-semibold">{{ $part['title'] }}</div>
                    <p>{{ $part['direction'] === 'payable' ? __('share.recorded_payable') : __('share.recorded_receivable') }} · {{ __('promises.subjects.'.$part['subject_type']) }}</p>
                    @if ($part['due_on'])<p>{{ __('share.agreement_due', ['date' => $part['due_on']]) }}</p>@endif
                    @if ($part['quantity'])<p>{{ $part['quantity']['name'] }} · {{ $part['quantity']['total'] }} {{ $part['quantity']['unit'] }}</p>@endif
                    @if ($part['done_criteria'])<p>{{ $part['done_criteria'] }}</p>@endif
                    @foreach ($part['shares'] as $allocation)
                        <p>{{ $allocation['name'] }} · {{ $allocation['share_bps'] / 100 }}%</p>
                    @endforeach
                </div>
            @endforeach
        </section>

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.balance') }}</h2>
            <div class="mt-4 space-y-2">
                @forelse ($balances as $balance)
                    <div class="flex flex-wrap items-center justify-between gap-3 text-sm">
                        <span>{{ $balance['obligation_title'] }} · {{ $balance['direction'] }}</span>
                        <span class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($balance['amount_minor'], $balance['currency']) }}</span>
                    </div>
                @empty
                    <p class="text-sm text-zinc-500">{{ __('share.no_balance') }}</p>
                @endforelse
            </div>
            @if ($disputed_balances !== [])
                <h3 class="mt-5 text-sm font-semibold">{{ __('share.disputed_balances_title') }}</h3>
                <div class="mt-2 space-y-2">
                    @foreach ($disputed_balances as $balance)
                        <div class="flex flex-wrap items-center justify-between gap-3 text-sm text-amber-900 dark:text-amber-200">
                            <span>{{ $balance['obligation_title'] }} · {{ $balance['direction'] }}</span>
                            <span class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($balance['amount_minor'], $balance['currency']) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
            @foreach ($record['obligations'] as $obligationRow)
                @if ($obligationRow['last_confirmed_on'])
                    <p class="mt-2 text-xs text-zinc-500">{{ __('share.last_confirmed_on', ['date' => $obligationRow['last_confirmed_on']]) }}@if ($obligationRow['balance_stale']) · {{ __('share.balance_may_be_stale') }} @endif</p>
                @endif
            @endforeach
        </section>

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.balance_breakdown') }}</h2>
            <div class="mt-4 space-y-3">
                @forelse ($breakdowns as $breakdown)
                    <div class="rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900">
                        <div class="font-medium">{{ $breakdown['obligation_title'] }} · {{ $breakdown['currency'] }}</div>
                        <div class="mt-1 text-zinc-600 dark:text-zinc-300">
                            {{ __('share.borrowed') }} {{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['borrowed_minor'], $breakdown['currency']) }}
                            · {{ __('share.charges') }} {{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['charges_minor'], $breakdown['currency']) }}
                            · {{ __('share.net_settled') }} {{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['net_settled_minor'], $breakdown['currency']) }}
                        </div>
                        <div class="mt-1 text-zinc-500 dark:text-zinc-400">
                            {{ __('share.unpaid_principal') }} {{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['unpaid_principal_minor'], $breakdown['currency']) }}
                            · {{ __('share.unpaid_charges') }} {{ \App\Features\PromiseTracker\Domain\Money\Money::display($breakdown['unpaid_charges_minor'], $breakdown['currency']) }}
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-zinc-500">{{ __('share.no_breakdown') }}</p>
                @endforelse
            </div>
        </section>

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.instalments') }}</h2>
            <div class="mt-4 divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($instalments as $instalment)
                    <div class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                        <span>{{ __('share.instalment_sequence', ['sequence' => $instalment['sequence']]) }} · {{ $instalment['due_on'] }} · {{ __('share.instalment_statuses.'.$instalment['status']) }}</span>
                        <span class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($instalment['paid_minor'], $instalment['currency']) }} / {{ \App\Features\PromiseTracker\Domain\Money\Money::display($instalment['amount_minor'], $instalment['currency']) }}</span>
                    </div>
                @empty
                    <p class="py-3 text-sm text-zinc-500">{{ __('share.no_instalments') }}</p>
                @endforelse
            </div>
        </section>

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.terms') }}</h2>
            <div class="mt-4 space-y-3">
                @forelse ($terms as $term)
                    <div class="rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900">
                        <div class="font-medium">{{ $term['obligation_title'] }}</div>
                        <div class="mt-1 text-zinc-600 dark:text-zinc-300">
                            {{ __('share.charge_modes.'.$term['mode']) }} · {{ __('share.charge_kinds.'.$term['kind']) }}@if ($term['basis']) · {{ __('share.charge_bases.'.$term['basis']) }}@endif
                            @if ($term['rate'])
                                · {{ $term['period'] ? __('share.rate_per_period', ['rate' => $term['rate'], 'period' => __('share.charge_periods.'.$term['period'])]) : __('share.rate_without_period', ['rate' => $term['rate']]) }}
                            @endif
                        </div>
                        <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ __('share.grace_period', ['days' => $term['grace_days'], 'allocation' => __('share.allocation_orders.'.$term['allocation_order'])]) }}</div>
                        @if ($term['cap_minor'] !== null)
                            <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ __('share.lifetime_cap', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display($term['cap_minor'], $term['currency'])]) }}</div>
                        @endif
                        @if ($term['total_payable_minor'] !== null)
                            <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ __('share.total_payable', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display($term['total_payable_minor'], $term['currency'])]) }}</div>
                        @endif
                        @if ($term['penalty_kind'] !== 'none')
                            @if ($term['penalty_kind'] === 'fixed')
                                <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ __('share.fixed_penalty', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display($term['penalty_value'], $term['currency'])]) }}</div>
                            @elseif ($term['penalty_kind'] === 'percent_of_overdue')
                                <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ __('share.percentage_penalty', ['percent' => number_format($term['penalty_value'] / 100, 2)]) }}</div>
                            @endif
                        @endif
                        @if ($term['is_formal'])
                            <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ __('share.formal_promise') }}</div>
                        @endif
                        @if ($term['fixed_total_agreed_upfront_at'])
                            <div class="mt-1 text-zinc-600 dark:text-zinc-300">{{ __('share.fixed_agreed_date', ['date' => $term['fixed_total_agreed_upfront_at']->format('d M Y')]) }}</div>
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-zinc-500">{{ __('share.no_terms') }}</p>
                @endforelse
            </div>
        </section>

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.movements') }}</h2>
            <div class="mt-4 divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($movements as $movement)
                    <div class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                        <span>{{ $movement['title'] }} · {{ __('share.money_entries.'.$movement['entry']) }} · {{ $movement['occurred_on'] }}</span>
                        <span class="font-semibold">{{ \App\Features\PromiseTracker\Domain\Money\Money::display($movement['amount_minor'], $movement['currency']) }}</span>
                    </div>
                @empty
                    <p class="py-3 text-sm text-zinc-500">{{ __('share.no_movements') }}</p>
                @endforelse
                @foreach ($returns as $return)
                    <div class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                        <span>{{ $return['title'] }} · {{ __('share.returned', ['date' => $return['occurred_on']]) }}</span>
                        <span class="font-semibold">{{ $return['quantity'] }}</span>
                    </div>
                @endforeach
            </div>
        </section>

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.guarantors') }}</h2>
            <ul class="mt-3 space-y-2 text-sm text-zinc-600 dark:text-zinc-300">
                @forelse ($guarantors as $guarantor)
                    <li>{{ $guarantor }}</li>
                @empty
                    <li>{{ __('share.no_guarantors') }}</li>
                @endforelse
            </ul>
        </section>

        @if ($share['verification_level']->value !== 'verified')
            <section class="app-card rounded-2xl p-6 sm:p-8">
                <h2 class="text-lg font-semibold">{{ __('share.verification_request') }}</h2>
                <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ __('share.verification_explain') }}</p>
                <form method="POST" action="{{ route('shares.verification.request', ['token' => request()->route('token'), 'lang' => app()->getLocale()]) }}" class="mt-4">
                    @csrf
                    <button type="submit" class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-semibold">{{ __('share.verification_request') }}</button>
                    @error('share')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                </form>
                <form method="POST" action="{{ route('shares.verification.verify', ['token' => request()->route('token'), 'lang' => app()->getLocale()]) }}" class="mt-4 flex flex-wrap items-end gap-3">
                    @csrf
                    <label class="block text-sm font-medium">{{ __('share.verification_code_label') }}
                        <input name="code" required inputmode="numeric" maxlength="6" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <button type="submit" class="app-primary-link rounded-lg px-4 py-2.5 text-sm font-semibold">{{ __('share.verification_verify') }}</button>
                    @error('code')<p class="w-full text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                </form>
            </section>
        @endif

        @auth
            <section class="app-card rounded-2xl p-6 sm:p-8">
                <h2 class="text-lg font-semibold">{{ __('share.account_link_title') }}</h2>
                <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-300">{{ __('share.account_link_explain') }}</p>
                @if (($account_link ?? null) !== null)
                    <form method="POST" action="{{ route('shares.unlink-account', ['token' => request()->route('token'), 'lang' => app()->getLocale()]) }}" class="mt-4">
                        @csrf
                        <button type="submit" class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-semibold">{{ __('share.account_unlink') }}</button>
                    </form>
                @else
                    <form method="POST" action="{{ route('shares.link-account', ['token' => request()->route('token'), 'lang' => app()->getLocale()]) }}" class="mt-4 space-y-3">
                        @csrf
                        <label class="flex items-start gap-2 text-sm">
                            <input type="checkbox" name="consent" value="1" required class="mt-1 rounded border-zinc-300 text-emerald-600" />
                            <span>{{ __('share.account_link_consent') }}</span>
                        </label>
                        <button type="submit" class="app-primary-link rounded-lg px-4 py-2.5 text-sm font-semibold">{{ __('share.account_link') }}</button>
                        @error('share')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                        @error('consent')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    </form>
                @endif
            </section>
        @endauth

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.proposals_title') }}</h2>
            <div class="mt-4 space-y-4">
                @forelse ($proposals as $proposal)
                    <div class="rounded-xl bg-zinc-50 px-4 py-3 text-sm dark:bg-zinc-900">
                        <div class="font-medium">
                            {{ __('proposals.kinds.'.$proposal['kind']->value) }} · {{ __('proposals.statuses.'.$proposal['status']->value) }} · {{ __('proposals.version', ['version' => $proposal['version']]) }}
                            @if ($proposal['obligation_title']) · {{ $proposal['obligation_title'] }} @endif
                        </div>
                        <div class="mt-1 text-zinc-600 dark:text-zinc-300">
                            {{ __('proposals.from', ['name' => $proposal['originator_name']]) }} · {{ __('proposals.expires', ['date' => $proposal['expires_at']]) }}
                            @if ($proposal['rationale']) · {{ $proposal['rationale'] }} @endif
                        </div>
                        <div class="mt-1 text-zinc-600 dark:text-zinc-300">
                            @if ($proposal['kind']->value === 'due_date_extension')
                                {{ __('proposals.terms.due_date_on', ['date' => \Illuminate\Support\Carbon::parse($proposal['terms']['due_on'])->format('d M Y')]) }}
                            @elseif ($proposal['kind']->value === 'pause')
                                {{ ($proposal['terms']['until_on'] ?? null) ? __('proposals.terms.pause_until', ['date' => \Illuminate\Support\Carbon::parse($proposal['terms']['until_on'])->format('d M Y')]) : __('proposals.terms.pause_open') }}
                            @elseif ($proposal['kind']->value === 'partial_forgiveness')
                                {{ __('proposals.terms.forgive', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal['terms']['amount_minor'], (string) $proposal['terms']['currency'])]) }}
                            @elseif ($proposal['kind']->value === 'revised_instalments')
                                {{ __('proposals.terms.instalments', ['count' => $proposal['terms']['count'], 'frequency' => __('proposals.terms.'.$proposal['terms']['frequency'])]) }}
                            @elseif ($proposal['kind']->value === 'reduced_charge')
                                {{ __('proposals.terms.reduced_charge', ['kind' => __('proposals.charge.kind_values.'.$proposal['terms']['kind']), 'rate' => $proposal['terms']['rate'] ?? __('proposals.terms.not_set'), 'cap' => isset($proposal['terms']['cap_minor']) && $proposal['terms']['cap_minor'] !== null ? \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal['terms']['cap_minor'], (string) $proposal['terms']['currency']) : __('proposals.terms.no_cap'), 'total' => isset($proposal['terms']['total_payable_minor']) && $proposal['terms']['total_payable_minor'] !== null ? \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal['terms']['total_payable_minor'], (string) $proposal['terms']['currency']) : __('proposals.terms.not_set')]) }}
                            @elseif ($proposal['kind']->value === 'alternate_settlement')
                                {{ __('proposals.terms.alternate_settlement', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal['terms']['amount_minor'], (string) $proposal['terms']['currency'])]) }}
                            @elseif ($proposal['kind']->value === 'tri_party_settlement')
                                {{ __('proposals.terms.settlement', ['amount' => \App\Features\PromiseTracker\Domain\Money\Money::display((int) $proposal['terms']['amount_minor'], (string) $proposal['terms']['currency'])]) }}
                            @endif
                        </div>
                        @if ($proposal['actionable'])
                            <div class="mt-3 grid gap-3 sm:grid-cols-2">
                                <form method="POST" action="{{ route('shares.proposals.respond', ['token' => request()->route('token'), 'proposal' => $proposal['id'], 'lang' => app()->getLocale()]) }}" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    <input type="hidden" name="response" value="accept" />
                                    <label class="block text-sm font-medium">{{ __('share.your_name') }}
                                        <input name="name" required maxlength="255" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                    </label>
                                    <button type="submit" class="app-primary-link rounded-lg px-4 py-2.5 text-sm font-semibold">{{ __('share.accept_proposal') }}</button>
                                </form>
                                <form method="POST" action="{{ route('shares.proposals.respond', ['token' => request()->route('token'), 'proposal' => $proposal['id'], 'lang' => app()->getLocale()]) }}" class="flex flex-wrap items-end gap-2">
                                    @csrf
                                    <input type="hidden" name="response" value="decline" />
                                    <label class="block text-sm font-medium">{{ __('share.your_name') }}
                                        <input name="name" required maxlength="255" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                    </label>
                                    <button type="submit" class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-semibold">{{ __('share.decline_proposal') }}</button>
                                </form>
                                <form method="POST" action="{{ route('shares.proposals.counter', ['token' => request()->route('token'), 'proposal' => $proposal['id'], 'lang' => app()->getLocale()]) }}" class="grid gap-2 sm:col-span-2">
                                    @csrf
                                    <label class="block text-sm font-medium">{{ __('share.your_name') }}
                                        <input name="name" required maxlength="255" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                    </label>
                                    <label class="block text-sm font-medium">{{ __('proposals.kind') }}
                                        <select name="kind" required class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                                            <option value="due_date_extension">{{ __('proposals.kinds.due_date_extension') }}</option>
                                            <option value="pause">{{ __('proposals.kinds.pause') }}</option>
                                            <option value="partial_forgiveness">{{ __('proposals.kinds.partial_forgiveness') }}</option>
                                            <option value="revised_instalments">{{ __('proposals.kinds.revised_instalments') }}</option>
                                            <option value="reduced_charge">{{ __('proposals.kinds.reduced_charge') }}</option>
                                            <option value="alternate_settlement">{{ __('proposals.kinds.alternate_settlement') }}</option>
                                        </select>
                                    </label>
                                    <label class="block text-sm font-medium">{{ __('proposals.alternate_other') }}
                                        <input type="hidden" name="otherObligationId" value="{{ $proposal['terms']['other_obligation_id'] ?? '' }}" />
                                        <input name="charge[mode]" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" value="manual" />
                                        <span class="text-xs text-zinc-500">{{ __('proposals.charge.mode_help') }} · {{ __('proposals.charge.kind_label') }}: <input name="charge[kind]" class="mx-1 inline-block w-24 rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" value="none" placeholder="none|interest|profit" /></span>
                                        <input name="charge[rate]" inputmode="decimal" placeholder="{{ __('proposals.charge.rate') }}" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input name="charge[basis]" placeholder="{{ __('proposals.charge.basis') }}" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input name="charge[period]" placeholder="{{ __('proposals.charge.period') }}" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input name="charge[graceDays]" inputmode="numeric" value="0" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input name="charge[cap]" inputmode="decimal" placeholder="{{ __('proposals.charge.cap') }}" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input name="charge[totalPayable]" inputmode="decimal" placeholder="{{ __('proposals.charge.total_payable') }}" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input name="charge[penaltyKind]" value="none" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input name="charge[penaltyValue]" inputmode="decimal" placeholder="{{ __('proposals.charge.penalty_value') }}" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input name="charge[allocationOrder]" value="charges_first" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                        <input type="hidden" name="charge[isFormal]" value="0" />
                                        <input type="hidden" name="charge[fixedTotalAgreedUpfront]" value="0" />
                                    </label>
                                    <label class="block text-sm font-medium">{{ __('share.new_due_date') }}
                                        <input type="date" name="dueOn" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                    </label>
                                    <label class="block text-sm font-medium">{{ __('share.pause_until') }}
                                        <input type="date" name="untilOn" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                    </label>
                                    <label class="block text-sm font-medium">{{ __('share.forgive_amount') }}
                                        <input name="amount" inputmode="decimal" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                    </label>
                                    <input type="hidden" name="currency" value="{{ $proposal['terms']['currency'] ?? '' }}" />
                                    <label class="block text-sm font-medium">{{ __('share.instalment_count') }}
                                        <input name="count" inputmode="numeric" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                    </label>
                                    <label class="block text-sm font-medium">{{ __('share.first_due_date') }}
                                        <input type="date" name="firstDueOn" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                                    </label>
                                    <input type="hidden" name="frequency" value="monthly" />
                                    <button type="submit" class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-semibold">{{ __('share.counter_proposal') }}</button>
                                </form>
                            </div>
                            @error('proposal')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                            @error('share')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                            @error('name')<p class="mt-2 text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                        @endif
                    </div>
                @empty
                    <p class="text-sm text-zinc-500">{{ __('share.no_proposals') }}</p>
                @endforelse
            </div>
            <p class="mt-3 text-xs text-zinc-500">{{ __('proposals.legal_note') }}</p>
        </section>

        @if ($payment_options !== [])
            <section class="app-card rounded-2xl p-6 sm:p-8" x-data="{ financialHash: '' }">
                <h2 class="text-lg font-semibold">{{ __('share.report_payment_title') }}</h2>
                <form method="POST" action="{{ route('shares.payments.report', ['token' => request()->route('token'), 'lang' => app()->getLocale()]) }}" class="mt-4 space-y-4">
                    @csrf
                    <input type="hidden" name="submission_key" value="{{ \Illuminate\Support\Str::uuid() }}" />
                    <label class="block text-sm font-medium">{{ __('share.your_name') }}
                        <input name="name" required maxlength="255" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <label class="block text-sm font-medium">{{ __('share.payment_obligation') }}
                        <select name="obligationId" required x-on:change="financialHash = $event.target.selectedOptions[0].dataset.hash" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                            <option value="">{{ __('share.disputed_obligation') }}</option>
                            @foreach ($payment_options as $option)
                                <option value="{{ $option['id'] }}" data-hash="{{ $option['financial_hash'] }}">{{ $option['title'] }} · {{ $option['currency'] }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm font-medium">{{ __('share.payment_amount') }}
                        <input name="amount" required inputmode="decimal" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <label class="block text-sm font-medium">{{ __('share.payment_date') }}
                        <input type="date" name="occurredOn" required value="{{ now()->toDateString() }}" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <label class="block text-sm font-medium">{{ __('share.payment_reference') }}
                        <input name="reference" maxlength="255" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <label class="block text-sm font-medium">{{ __('share.note_optional') }}
                        <textarea name="note" maxlength="2000" rows="2" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900"></textarea>
                    </label>
                    <input type="hidden" name="financialHash" :value="financialHash" required />
                    <button type="submit" class="rounded-lg border border-zinc-300 px-4 py-2.5 text-sm font-semibold">{{ __('share.report_payment') }}</button>
                    @error('amount')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('reference')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('financialHash')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                </form>
            </section>
        @endif

        <section class="app-card rounded-2xl p-6 sm:p-8">
            <h2 class="text-lg font-semibold">{{ __('share.shared_evidence_title') }}</h2>
            <div class="mt-3 space-y-2 text-sm">
                @forelse ($shared_evidence as $evidence)
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <span>{{ __('promises.attachment_categories.'.$evidence['category']->value) }} · {{ $evidence['created_at'] }}</span>
                        <a class="underline" href="{{ route('shares.evidence.download', ['token' => request()->route('token'), 'attachment' => $evidence['id'], 'lang' => app()->getLocale()]) }}">{{ __('share.evidence_download') }}</a>
                    </div>
                @empty
                    <p class="text-zinc-500">{{ __('share.no_shared_evidence') }}</p>
                @endforelse
            </div>
        </section>

        @if ($show_acknowledge_form)
            <section class="app-card rounded-2xl p-6 sm:p-8">
                <form method="POST" action="{{ route('shares.acknowledge', ['token' => request()->route('token'), 'lang' => app()->getLocale()]) }}" class="space-y-4">
                    @csrf
                    <label class="block text-sm font-medium">{{ __('share.your_name') }}
                        <input name="name" required maxlength="255" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <p class="text-sm text-zinc-600 dark:text-zinc-300">{{ __('share.acknowledgement_evidence_only') }}</p>
                    <input type="hidden" name="agreementHash" value="{{ $agreement_hash }}" />
                    <button type="submit" class="app-primary-link rounded-lg px-4 py-2.5 text-sm font-semibold">{{ __('share.acknowledge') }}</button>
                    @error('share')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('agreementHash')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                </form>
            </section>
        @endif

        @if ($dispute_options !== [])
            <section class="app-card rounded-2xl p-6 sm:p-8" x-data="{ disputeHash: '', aspect: 'obligation' }">
                <form method="POST" action="{{ route('shares.dispute', ['token' => request()->route('token'), 'lang' => app()->getLocale()]) }}" class="space-y-4">
                    @csrf
                    <label class="block text-sm font-medium">{{ __('share.your_name') }}
                        <input name="name" required maxlength="255" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <label class="block text-sm font-medium">{{ __('share.disputed_obligation') }}
                        <select name="obligationId" required x-on:change="disputeHash = $event.target.selectedOptions[0].dataset.hash" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                            <option value="">{{ __('share.disputed_obligation') }}</option>
                            @foreach ($dispute_options as $option)
                                <option value="{{ $option['id'] }}" data-hash="{{ $option['dispute_hash'] }}">{{ $option['title'] }} · {{ $option['direction'] }} · {{ $option['subject'] }}{{ $option['due_on'] ? ' · '.$option['due_on'] : '' }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-sm font-medium">{{ __('share.dispute_aspect') }}
                        <select name="aspect" required x-model="aspect" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900">
                            <option value="obligation">{{ __('share.dispute_aspect_obligation') }}</option>
                            <option value="amount">{{ __('share.dispute_aspect_amount') }}</option>
                            <option value="date">{{ __('share.dispute_aspect_date') }}</option>
                            <option value="terms">{{ __('share.dispute_aspect_terms') }}</option>
                        </select>
                    </label>
                    <label class="block text-sm font-medium" x-show="aspect === 'amount'">{{ __('share.claimed_amount') }}
                        <input name="claimedAmount" inputmode="decimal" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <label class="block text-sm font-medium" x-show="aspect === 'date'">{{ __('share.claimed_date') }}
                        <input type="date" name="claimedOn" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900" />
                    </label>
                    <input type="hidden" name="disputeHash" :value="disputeHash" required />
                    @error('disputeHash')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('obligationId')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('aspect')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('claimedAmount')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('claimedOn')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    @error('share')<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@enderror
                    <label class="block text-sm font-medium">{{ __('share.note_optional') }}
                        <textarea name="note" maxlength="2000" rows="3" class="mt-1 block w-full rounded-lg border-zinc-300 text-sm dark:border-zinc-700 dark:bg-zinc-900"></textarea>
                    </label>
                    <button type="submit" class="rounded-lg border border-amber-300 px-4 py-2.5 text-sm font-semibold text-amber-900">{{ __('share.dispute') }}</button>
                </form>
            </section>
        @endif
    </main>
</x-layouts::auth>
