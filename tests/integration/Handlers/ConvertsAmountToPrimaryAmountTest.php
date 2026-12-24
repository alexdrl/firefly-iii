<?php

/*
 * ConvertsAmountToPrimaryAmountTest.php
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

namespace Tests\integration\Handlers;

use Carbon\Carbon;
use FireflyIII\Handlers\ExchangeRate\ConversionParameters;
use FireflyIII\Handlers\ExchangeRate\ConvertsAmountToPrimaryAmount;
use FireflyIII\Models\Transaction;
use FireflyIII\Models\TransactionCurrency;
use FireflyIII\Repositories\Account\AccountRepositoryInterface;
use FireflyIII\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use Illuminate\Support\Facades\DB;
use Tests\integration\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class ConvertsAmountToPrimaryAmountTest extends TestCase
{
    /**
     * With conversion switched off there is nothing to write for a new transaction, so the observer must not
     * issue UPDATEs of the transactions table while the group is stored.
     */
    public function testStoringWithoutConversionWritesNoUpdates(): void
    {
        $user      = $this->createAuthenticatedUser();
        $this->actingAs($user);
        $eur       = TransactionCurrency::query()->where('code', 'EUR')->firstOrFail();
        $group     = $user->userGroup;
        $group->currencies()->syncWithoutDetaching([$eur->id]);
        DB::table('transaction_currency_user_group')->where('user_group_id', $group->id)->where('transaction_currency_id', $eur->id)->update(['group_default' => 1]);

        /** @var AccountRepositoryInterface $accounts */
        $accounts  = app(AccountRepositoryInterface::class);
        $accounts->setUser($user);
        $asset     = $accounts->store(['name' => 'Main', 'account_type_name' => 'asset', 'account_role' => 'defaultAsset', 'active' => true, 'currency_id' => $eur->id]);

        $updates   = [];
        DB::listen(static function ($query) use (&$updates): void {
            if (str_starts_with($query->sql, 'update "transactions"')) {
                $updates[] = $query->sql;
            }
        });

        /** @var TransactionGroupRepositoryInterface $repository */
        $repository = app(TransactionGroupRepositoryInterface::class);
        $repository->setUser($user);
        $created    = $repository->store([
            'user'                    => $user,
            'user_group'              => $group,
            'apply_rules'             => false,
            'fire_webhooks'           => false,
            'group_title'             => null,
            'error_if_duplicate_hash' => false,
            'transactions'            => [[
                'type'             => 'withdrawal',
                'date'             => Carbon::parse('2026-12-05'),
                'amount'           => '12.50',
                'description'      => 'Spent',
                'source_id'        => $asset->id,
                'destination_name' => 'A shop',
                'currency_id'      => $eur->id,
                'order'            => 0,
                'reconciled'       => false,
            ]],
        ]);

        // running balances are written by the group event (a separate, listener-driven step), never by this observer.
        $observerUpdates = array_filter($updates, static fn (string $sql): bool => str_contains($sql, 'native_'));
        self::assertSame([], array_values($observerUpdates), 'The observer must not write native amounts that are already empty.');

        foreach ($created->transactionJournals as $journal) {
            foreach (Transaction::query()->where('transaction_journal_id', $journal->id)->get() as $transaction) {
                self::assertNull($transaction->native_amount);
                self::assertNull($transaction->native_foreign_amount);
                self::assertSame(0, bccomp('12.50', ltrim((string) $transaction->amount, '-'), 2));
            }
        }
    }

    /**
     * A leftover native amount is still cleared when conversion is off.
     */
    public function testLeftoverNativeAmountIsStillCleared(): void
    {
        $user       = $this->createAuthenticatedUser();
        $this->actingAs($user);
        $eur        = TransactionCurrency::query()->where('code', 'EUR')->firstOrFail();
        $user->userGroup->currencies()->syncWithoutDetaching([$eur->id]);

        /** @var AccountRepositoryInterface $accounts */
        $accounts   = app(AccountRepositoryInterface::class);
        $accounts->setUser($user);
        $asset      = $accounts->store(['name' => 'Main', 'account_type_name' => 'asset', 'account_role' => 'defaultAsset', 'active' => true, 'currency_id' => $eur->id]);

        $transaction = Transaction::query()->where('account_id', $asset->id)->first();
        if (null === $transaction) {
            // an opening balance is not needed: make a bare row to hold a stale value.
            $journalId = DB::table('transaction_journals')->insertGetId([
                'user_id' => $user->id, 'user_group_id' => $user->user_group_id, 'transaction_type_id' => 1,
                'transaction_currency_id' => $eur->id, 'description' => 'x', 'date' => '2026-12-05 00:00:00',
                'order' => 0, 'tag_count' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $id          = DB::table('transactions')->insertGetId([
                'account_id' => $asset->id, 'transaction_journal_id' => $journalId, 'transaction_currency_id' => $eur->id,
                'amount' => '5', 'native_amount' => '7', 'reconciled' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $transaction = Transaction::query()->findOrFail($id);
        }
        $transaction->native_amount = '7';
        $transaction->saveQuietly();

        $params                     = new ConversionParameters();
        $params->user               = $user;
        $params->model              = $transaction->fresh();
        $params->originalCurrency   = $eur;
        $params->date               = Carbon::parse('2026-12-05');
        $params->amountField        = 'amount';
        $params->primaryAmountField = 'native_amount';
        ConvertsAmountToPrimaryAmount::convert($params);

        self::assertNull(DB::table('transactions')->where('id', $transaction->id)->value('native_amount'));
    }
}
