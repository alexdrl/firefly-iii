<?php

/*
 * AccountBalanceCalculatorTest.php
 *
 * This file is part of Firefly III (https://github.com/firefly-iii).
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see https://www.gnu.org/licenses/.
 */

declare(strict_types=1);

namespace Tests\integration\Support\Models;

use Carbon\Carbon;
use FireflyIII\Models\Account;
use FireflyIII\Models\Transaction;
use FireflyIII\Models\TransactionCurrency;
use FireflyIII\Models\TransactionJournal;
use FireflyIII\Repositories\Account\AccountRepositoryInterface;
use FireflyIII\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use FireflyIII\Support\Models\AccountBalanceCalculator;
use FireflyIII\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\integration\TestCase;

/**
 * Builds a ledger with back-dated entries, same-day entries, transfers between currencies and split
 * transactions, edits and deletes it, and after every step checks every stored running balance against
 * an independent cumulative sum.
 *
 * @internal
 *
 * @coversNothing
 */
final class AccountBalanceCalculatorTest extends TestCase
{
    private User $user;
    private array $assets = [];
    private array $currencies = [];

    public function testRunningBalancesAgreeWithAnIndependentSum(): void
    {
        mt_srand(20261224);
        $this->user = $this->createAuthenticatedUser();
        $this->actingAs($this->user);
        $group      = $this->user->userGroup;
        foreach (['EUR', 'USD'] as $code) {
            $this->currencies[$code] = TransactionCurrency::query()->where('code', $code)->firstOrFail();
            $group->currencies()->syncWithoutDetaching([$this->currencies[$code]->id]);
        }
        DB::table('transaction_currency_user_group')->where('user_group_id', $group->id)->where('transaction_currency_id', $this->currencies['EUR']->id)->update(['group_default' => 1]);

        /** @var AccountRepositoryInterface $accounts */
        $accounts = app(AccountRepositoryInterface::class);
        $accounts->setUser($this->user);
        foreach ([['Main', 'EUR'], ['Second', 'EUR'], ['Dollars', 'USD']] as [$name, $code]) {
            $this->assets[$name] = $accounts->store(['name' => $name, 'account_type_name' => 'asset', 'account_role' => 'defaultAsset', 'active' => true, 'currency_id' => $this->currencies[$code]->id]);
        }

        $journals = [];
        for ($i = 0; $i < 60; ++$i) {
            $journals[] = $this->randomEntry();
            if (0 === $i % 7) {
                $this->assertBalances(sprintf('after entry %d', $i));
            }
        }
        $this->assertBalances('after the ledger was built');

        // edits: change an amount, then move an entry in time (in both directions), like the edit screen does.
        for ($i = 0; $i < 8; ++$i) {
            /** @var TransactionJournal $journal */
            $journal = $journals[mt_rand(0, count($journals) - 1)];
            $journal->refresh();
            $old     = Carbon::parse($journal->date);
            if (0 === $i % 2) {
                foreach ($journal->transactions as $transaction) {
                    $transaction->amount = bcmul((string) $transaction->amount, '1.5', 12);
                    $transaction->saveQuietly();
                }
                $new = $old;
            } else {
                $new = $old->copy()->addDays(mt_rand(-20, 20))->setTime(mt_rand(0, 23), 0);
                $journal->date = $new;
                $journal->saveQuietly();
                $journal->transactionJournalMeta()->updateOrCreate(['name' => '_internal_previous_date'], ['data' => $old->format('Y-m-d H:i:s')]);
            }
            // like the listener after an edit: from the earlier of the new and the previous date.
            $touched = new Collection();
            foreach ($journal->refresh()->transactions as $transaction) {
                $touched->push($transaction->account);
            }
            AccountBalanceCalculator::optimizedCalculation($touched->unique('id'), $new->lt($old) ? $new : $old);
            $this->assertBalances(sprintf('after edit %d', $i));
        }

        // deletes.
        for ($i = 0; $i < 5; ++$i) {
            $journal  = $journals[$i * 5]->refresh();
            $touched  = new Collection();
            foreach ($journal->transactions as $transaction) {
                $touched->push($transaction->account);
            }
            $date     = Carbon::parse($journal->date);
            $journal->transactions()->delete();
            $journal->delete();
            AccountBalanceCalculator::optimizedCalculation($touched->unique('id'), $date);
            $this->assertBalances(sprintf('after delete %d', $i));
        }

        // and a complete rebuild leaves the same numbers.
        $before = $this->dump();
        AccountBalanceCalculator::recalculateAll(true);
        $this->assertBalances('after a full recalculation');
        $after  = $this->dump();
        self::assertSame(count($before), count($after));
        foreach ($before as $index => $row) {
            self::assertSame($row['id'], $after[$index]['id']);
            self::assertTrue($this->same((string) $row['balance_before'], (string) $after[$index]['balance_before']), sprintf('balance_before of #%d changed', $row['id']));
            self::assertTrue($this->same((string) $row['balance_after'], (string) $after[$index]['balance_after']), sprintf('balance_after of #%d changed', $row['id']));
        }
    }

    /**
     * Back-dated entries must not cost one UPDATE per later transaction.
     */
    public function testBackdatedEntryNeedsFewUpdates(): void
    {
        $this->user = $this->createAuthenticatedUser();
        $this->actingAs($this->user);
        $eur        = TransactionCurrency::query()->where('code', 'EUR')->firstOrFail();
        $this->user->userGroup->currencies()->syncWithoutDetaching([$eur->id]);
        DB::table('transaction_currency_user_group')->where('user_group_id', $this->user->userGroup->id)->where('transaction_currency_id', $eur->id)->update(['group_default' => 1]);
        $this->currencies = ['EUR' => $eur];

        /** @var AccountRepositoryInterface $accounts */
        $accounts   = app(AccountRepositoryInterface::class);
        $accounts->setUser($this->user);
        $this->assets['Main'] = $accounts->store(['name' => 'Main', 'account_type_name' => 'asset', 'account_role' => 'defaultAsset', 'active' => true, 'currency_id' => $eur->id]);
        for ($i = 0; $i < 120; ++$i) {
            $this->store('withdrawal', 'Main', null, Carbon::parse('2026-12-01')->addHours($i), '1.00');
        }
        AccountBalanceCalculator::optimizedCalculation(new Collection());

        $first      = $this->store('withdrawal', 'Main', null, Carbon::parse('2026-11-01'), '5.00');

        $updates    = 0;
        DB::listen(static function ($query) use (&$updates): void {
            if (str_starts_with($query->sql, 'update "transactions"') || str_starts_with($query->sql, 'UPDATE transactions') || str_starts_with($query->sql, 'update `transactions`')) {
                ++$updates;
            }
        });
        AccountBalanceCalculator::recalculateForJournal($first);

        // 121 journals x 2 rows are later than... the new one: all 240 rows of the account must change, in a few statements.
        self::assertLessThanOrEqual(5, $updates);
        $this->assertBalances('after the back-dated entry');
    }

    private function randomEntry(): TransactionJournal
    {
        $days   = mt_rand(0, 60);
        // several entries share a day, and some even the exact minute.
        $date   = Carbon::parse('2026-12-24 08:00:00')->subDays($days)->addMinutes(0 === mt_rand(0, 2) ? 0 : mt_rand(0, 3) * 30);
        $amount = match (mt_rand(0, 4)) {
            0       => sprintf('%d.%02d', mt_rand(1, 500), mt_rand(0, 99)),
            // SQLite hands decimals back as floats, which turn tiny numbers into "1.0E-12". Real databases do not.
            1       => 'sqlite' === DB::getDriverName() ? '0.0001' : '0.000000000001',
            2       => 'sqlite' === DB::getDriverName() ? sprintf('%d.%04d', mt_rand(1, 99999), mt_rand(0, 9999)) : sprintf('%d.%012d', mt_rand(1, 99999), mt_rand(0, 999999999999)),
            3       => '1234567890.5',
            default => sprintf('%d.50', mt_rand(1, 40)),
        };

        return match (mt_rand(0, 4)) {
            0       => $this->store('deposit', null, 'Main', $date, $amount),
            1       => $this->store('transfer', 'Main', 'Second', $date, $amount),
            2       => $this->store('transfer', 'Main', 'Dollars', $date, $amount, '1.07'),
            3       => $this->store('withdrawal', 'Dollars', null, $date, $amount),
            default => $this->store('withdrawal', 'Main', null, $date, $amount, null, 3),
        };
    }

    private function store(string $type, ?string $from, ?string $to, Carbon $date, string $amount, ?string $rate = null, int $splits = 1): TransactionJournal
    {
        /** @var TransactionGroupRepositoryInterface $repository */
        $repository = app(TransactionGroupRepositoryInterface::class);
        $repository->setUser($this->user);
        $rows       = [];
        for ($s = 0; $s < $splits; ++$s) {
            $source = null === $from ? ['source_name' => 'An employer'] : ['source_id' => $this->assets[$from]->id];
            $dest   = null === $to ? ['destination_name' => 'A shop'] : ['destination_id' => $this->assets[$to]->id];
            $row    = [
                'type'        => $type,
                'date'        => $date->copy(),
                'amount'      => $amount,
                'description' => sprintf('%s %s %d', $type, $amount, $s),
                'order'       => $s,
                'reconciled'  => false,
            ] + $source + $dest;
            $key    = null !== $from ? $from : $to;
            $row['currency_id'] = $this->currencies['Dollars' === $key ? 'USD' : 'EUR']->id;
            if (null !== $rate) {
                $row['foreign_currency_id'] = $this->currencies['USD']->id;
                $row['foreign_amount']      = bcmul($amount, $rate, 12);
            }
            $rows[] = $row;
        }
        $group      = $repository->store([
            'user'                    => $this->user,
            'user_group'              => $this->user->userGroup,
            'apply_rules'             => false,
            'fire_webhooks'           => false,
            'group_title'             => $splits > 1 ? 'Split' : null,
            'error_if_duplicate_hash' => false,
            'transactions'            => $rows,
        ]);
        /** @var TransactionJournal $journal */
        $journal    = $group->transactionJournals->first();
        AccountBalanceCalculator::recalculateForJournal($journal->refresh());

        return $journal;
    }

    /**
     * Exact (12 decimals) on real databases. SQLite keeps decimals as floating point numbers, so there a cent is the tolerance.
     */
    private function same(string $expected, string $actual): bool
    {
        if ('sqlite' !== DB::getDriverName()) {
            return 0 === bccomp($expected, $actual, 12);
        }

        return -1 === bccomp(ltrim(bcsub($expected, $actual, 12), '-'), '0.01', 12);
    }

    private function dump(): array
    {
        return DB::table('transactions')->orderBy('id')->get(['id', 'balance_before', 'balance_after', 'balance_dirty'])->map(fn ($r) => (array) $r)->all();
    }

    private function assertBalances(string $moment): void
    {
        $rows  = Transaction::leftJoin('transaction_journals', 'transaction_journals.id', '=', 'transactions.transaction_journal_id')
            ->whereNull('transactions.deleted_at')->whereNull('transaction_journals.deleted_at')
            ->orderBy('transaction_journals.date', 'asc')
            ->orderBy('transaction_journals.order', 'desc')
            ->orderBy('transaction_journals.id', 'asc')
            ->orderBy('transaction_journals.description', 'asc')
            ->orderBy('transactions.amount', 'asc')
            ->get(['transactions.id', 'transactions.account_id', 'transactions.transaction_currency_id', 'transactions.amount', 'transactions.balance_before', 'transactions.balance_after', 'transactions.balance_dirty'])
        ;
        $sums  = [];
        $count = 0;
        foreach ($rows as $row) {
            $key           = sprintf('%d-%d', $row->account_id, $row->transaction_currency_id);
            $before        = $sums[$key] ?? '0';
            $after         = bcadd($before, (string) $row->amount, 12);
            self::assertFalse((bool) $row->balance_dirty, sprintf('%s: transaction #%d is still dirty', $moment, $row->id));
            self::assertTrue($this->same($before, (string) $row->balance_before), sprintf('%s: transaction #%d balance_before is %s, expected %s', $moment, $row->id, $row->balance_before, $before));
            self::assertTrue($this->same($after, (string) $row->balance_after), sprintf('%s: transaction #%d balance_after is %s, expected %s', $moment, $row->id, $row->balance_after, $after));
            $sums[$key]    = $after;
            ++$count;
        }
        self::assertGreaterThan(0, $count);
    }
}
