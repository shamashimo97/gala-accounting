<?php

namespace App\Services\Statements;

use App\Models\AuditLog;
use App\Models\OwnerExpense;
use App\Models\Property;
use App\Models\User;
use App\Services\Hostaway\HostawayClient;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Owner expenses and extras for the monthly property statements.
 *
 * [RULE] They are allocated to the property statement only: no journal, no VAT, no invoice, no change to the
 * landlord ledger or the payable balance. Source of truth is Hostaway "Expenses & Extras"; anything missing
 * there can be entered here. An expense can be excluded from statements with a reason; it is never deleted.
 */
class OwnerExpenseService
{
    public function __construct(private HostawayClient $client) {}

    /**
     * Pull every expense and extra from Hostaway. Optional Dubai date window keeps only those dated in it.
     *
     * @return array{fetched: int, created: int, updated: int, unchanged: int, skipped: int}
     */
    public function pull(?string $from = null, ?string $to = null): array
    {
        $counts = ['fetched' => 0, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];

        foreach ($this->client->expenses() as $row) {
            $counts['fetched']++;
            $fields = $this->fields($row);

            if ($fields === null || ($from && $fields['expense_date'] < $from) || ($to && $fields['expense_date'] > $to)) {
                $counts['skipped']++;

                continue;
            }

            $expense = OwnerExpense::firstOrNew(['hostaway_expense_id' => $fields['hostaway_expense_id']]);
            $expense->fill($fields);

            if ($expense->exists && ! $expense->isDirty(array_keys($fields))) {
                $expense->forceFill(['payload' => $row, 'last_synced_at' => now()])->saveQuietly();
                $counts['unchanged']++;

                continue;
            }

            $expense->fill(['source' => 'hostaway', 'payload' => $row, 'last_synced_at' => now()]);
            $counts[$expense->exists ? 'updated' : 'created']++;
            $expense->save();
        }

        return $counts;
    }

    /** Enter an expense or extra by hand (not in Hostaway). */
    public function create(array $input, User $by): OwnerExpense
    {
        $data = Validator::make($input, [
            'property_id' => ['required', 'integer', Rule::exists('properties', 'id')],
            'expense_date' => ['required', 'date_format:Y-m-d'],
            'concept' => ['required', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'max:100'],
            'kind' => ['required', Rule::in(['expense', 'extra'])],
            'amount' => ['required', 'numeric', 'gt:0', 'max:9999999'],
        ])->validate();

        $amount = Money::fils($data['amount']);

        return OwnerExpense::create([
            'property_id' => $data['property_id'], 'expense_date' => $data['expense_date'], 'concept' => $data['concept'],
            'category' => $data['category'] ?? null, 'amount' => Money::decimal($data['kind'] === 'expense' ? -$amount : $amount),
            'source' => 'manual', 'created_by' => $by->id,
        ]);
    }

    /** Keep an expense off the statements, or put it back. A reason is required to exclude. */
    public function exclude(OwnerExpense $expense, bool $exclude, ?string $reason, User $by): OwnerExpense
    {
        if ($exclude && blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Say why this expense is kept off the owner statement.']);
        }

        $expense->update(['excluded' => $exclude, 'excluded_reason' => $exclude ? $reason : null]);
        AuditLog::record($exclude ? 'owner_expense.excluded' : 'owner_expense.included', $expense, meta: ['reason' => $reason], userId: $by->id);

        return $expense;
    }

    /** Assign a Hostaway expense with no (or the wrong) listing to a property. */
    public function assign(OwnerExpense $expense, ?Property $property): OwnerExpense
    {
        $expense->update(['property_id' => $property?->id]);

        return $expense;
    }

    /** The statement lines for a property-month, amounts in fils (negative = charged to the owner). */
    public function forStatement(Property $property, string $from, string $to): array
    {
        return OwnerExpense::forProperty($property)->allocated()->whereBetween('expense_date', [$from, $to])
            ->orderBy('expense_date')->orderBy('id')->get()
            ->map(fn (OwnerExpense $e) => [
                'id' => $e->id, 'date' => $e->expense_date->format('Y-m-d'), 'concept' => $e->concept, 'category' => $e->category,
                'source' => $e->source, 'hostaway_reservation_id' => $e->hostaway_reservation_id, 'amount' => Money::fils($e->amount),
            ])->all();
    }

    /** Hostaway's field names, read defensively: the expense endpoint's shape is not fixed in their docs. */
    private function fields(array $row): ?array
    {
        $id = (int) ($row['id'] ?? 0);
        $date = $row['expenseDate'] ?? $row['date'] ?? $row['insertedOn'] ?? null;
        $amount = $row['amount'] ?? $row['total'] ?? null;

        if ($id === 0 || blank($date) || $amount === null) {
            return null;
        }

        $categories = $row['categoriesNames'] ?? $row['categories'] ?? $row['category'] ?? null;
        if (is_array($categories)) {
            $categories = implode(', ', array_map(fn ($c) => is_array($c) ? ($c['name'] ?? '') : (string) $c, $categories));
        }

        return [
            'hostaway_expense_id' => $id,
            'hostaway_listing_id' => isset($row['listingMapId']) ? (int) $row['listingMapId'] : (isset($row['listingId']) ? (int) $row['listingId'] : null),
            'expense_date' => CarbonImmutable::parse($date)->toDateString(),
            'concept' => mb_substr(trim((string) ($row['concept'] ?? $row['description'] ?? $row['name'] ?? 'Expense')), 0, 255) ?: 'Expense',
            'category' => filled($categories) ? mb_substr((string) $categories, 0, 255) : null,
            'amount' => Money::decimal(Money::fils($amount)),
            'hostaway_reservation_id' => isset($row['reservationId']) ? (int) $row['reservationId'] : null,
            'hidden_in_hostaway' => (bool) ($row['isHidden'] ?? $row['hidden'] ?? $row['hideFromOwnerStatement'] ?? false),
        ];
    }
}
