<?php

declare(strict_types=1);

namespace Tests\integration\Api\Models\Transaction;

use Carbon\Carbon;
use FireflyIII\Models\TransactionCurrency;
use FireflyIII\Repositories\Account\AccountRepositoryInterface;
use FireflyIII\Repositories\TransactionGroup\TransactionGroupRepositoryInterface;
use Laravel\Passport\Passport;
use Tests\integration\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class ShowControllerTest extends TestCase
{
    public function testListWithoutTypeReturnsTransactions(): void
    {
        $user     = $this->createAuthenticatedUser();
        $currency = TransactionCurrency::query()->where('code', 'EUR')->first();
        $accounts = app(AccountRepositoryInterface::class);
        $accounts->setUser($user);
        $source   = $accounts->store(['name' => 'Checking', 'account_type_name' => 'asset', 'account_role' => 'defaultAsset', 'active' => true, 'currency_id' => $currency->id]);
        $groups   = app(TransactionGroupRepositoryInterface::class);
        $groups->setUser($user);
        $groups->store(['user' => $user, 'user_group' => $user->userGroup, 'apply_rules' => false, 'fire_webhooks' => false, 'group_title' => null, 'error_if_duplicate_hash' => false, 'transactions' => [
            ['type' => 'withdrawal', 'date' => Carbon::parse('2026-12-01'), 'amount' => '10', 'description' => 'Test', 'source_id' => $source->id, 'destination_name' => 'Shop', 'currency_id' => $currency->id, 'order' => 0, 'reconciled' => false],
        ]]);
        Passport::actingAs($user);

        foreach (['', '?type=default', '?type=all'] as $query) {
            $response = $this->getJson('/api/v1/transactions'.$query);
            $response->assertOk();
            self::assertSame(1, $response->json('meta.pagination.total'), sprintf('Query "%s"', $query));
        }
    }
}
