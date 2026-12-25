<?php

/*
 * SharedWriteLock.php
 * Copyright (c) 2026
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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace FireflyIII\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One write at a time per user, also between Firefly III and another program that
 * writes in the same database and takes the same PostgreSQL advisory lock. Running
 * balances are read and written back by a request in several steps, so two writes that
 * overlap can leave them wrong.
 *
 * It must run before the Binder middleware, which already reads the objects of the route.
 */
final class SharedWriteLock
{
    /**
     * @param string $scope "all" for a route that writes for every user, whatever its method
     */
    public function handle(Request $request, callable $next, string $scope = 'user'): mixed
    {
        $users = $this->users($request, $scope);
        if (0 === count($users)) {
            return $next($request);
        }
        $held  = $this->acquire($users);

        try {
            return $next($request);
        } finally {
            $this->release($held);
        }
    }

    /**
     * @param array<int, int> $users
     *
     * @return array<int, int> the ones that were locked
     */
    private function acquire(array $users): array
    {
        $held = [];

        try {
            DB::statement(sprintf("SET lock_timeout = '%ds'", (int) config('firefly.shared_write_lock_wait')));
            foreach ($users as $user) {
                DB::select('SELECT pg_advisory_lock(hashtext(?), ?::int)', [config('firefly.shared_write_lock'), $user]);
                $held[] = $user;
            }
        } catch (Throwable $e) {
            // Go on without it, which is how it works without this middleware.
            Log::error(sprintf('Could not get the shared write lock: %s', $e->getMessage()));
        }

        try {
            DB::statement('SET lock_timeout = DEFAULT');
        } catch (Throwable $e) {
            Log::error(sprintf('Could not reset the lock timeout: %s', $e->getMessage()));
        }

        return $held;
    }

    /**
     * If this fails the lock goes with the connection, at the end of the request.
     *
     * @param array<int, int> $users
     */
    private function release(array $users): void
    {
        try {
            foreach ($users as $user) {
                DB::select('SELECT pg_advisory_unlock(hashtext(?), ?::int)', [config('firefly.shared_write_lock'), $user]);
            }
        } catch (Throwable $e) {
            Log::error(sprintf('Could not release the shared write lock: %s', $e->getMessage()));
            DB::disconnect();
        }
    }

    /**
     * Whose data this request may write.
     *
     * @return array<int, int>
     */
    private function users(Request $request, string $scope): array
    {
        if ('' === (string) config('firefly.shared_write_lock') || 'pgsql' !== DB::connection()->getDriverName()) {
            return [];
        }
        if ('all' === $scope) {
            return DB::table('users')->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        }
        $user = $request->isMethodSafe() ? null : auth()->id();

        return null === $user ? [] : [(int) $user];
    }
}
