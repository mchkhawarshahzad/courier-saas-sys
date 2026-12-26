<?php

namespace App\Modules\Reports\Reports\Money;

use App\Modules\Finance\LedgerAudit;
use App\Modules\Finance\Models\JournalEntry;
use App\Modules\Reports\ReportFilters;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class FinancialAudit extends RecordReport
{
    public function key(): string
    {
        return 'financial-audit';
    }

    public function title(): string
    {
        return 'Financial audit';
    }

    public function text(): string
    {
        return 'Entries made by hand and reversals in the period, with who made them. The figures above show whether the whole ledger still adds up.';
    }

    public function companyWide(): bool
    {
        return true;
    }

    public function narrows(): array
    {
        return [];
    }

    public function columns(): array
    {
        return ['entry' => ['Entry'], 'date' => ['Date', 'date'], 'posted' => ['Posted', 'time'], 'kind' => ['Kind'], 'text' => ['Text'], 'by' => ['By'], 'amount' => ['Amount', 'money']];
    }

    public function summary(ReportFilters $filters): array
    {
        $problems = array_merge(...array_column(app(LedgerAudit::class)->run(), 'problems'));

        return ['Entries in the ledger' => JournalEntry::query()->count(), 'By hand' => $this->query($filters)->whereNull('reversal_of_id')->count(), 'Reversals' => $this->query($filters)->whereNotNull('reversal_of_id')->count(), 'Check of the ledger' => $problems === [] ? __('Right') : trans_choice('{1} 1 problem|[2,*] :count problems', count($problems))];
    }

    protected function query(ReportFilters $filters): Builder
    {
        return JournalEntry::query()->with('lines', 'original')->whereBetween('entry_date', [$filters->period->from->toDateString(), $filters->period->to->toDateString()])->where(fn ($q) => $q->whereIn('source_type', ['manual', 'bank_transfer'])->orWhereNotNull('reversal_of_id'));
    }

    /** @param  JournalEntry  $record */
    protected function row(Model $record): array
    {
        return ['entry' => (string) $record->number, 'date' => $record->entry_date->toDateString(), 'posted' => $record->created_at, 'kind' => $record->original ? __('Reversal of entry :n', ['n' => $record->original->number]) : __('By hand'), 'text' => $record->description, 'by' => $record->actor_name, 'amount' => $this->base($record->lines->reduce(fn (string $sum, $l) => bcadd($sum, $l->base_debit, 4), '0'))];
    }
}
