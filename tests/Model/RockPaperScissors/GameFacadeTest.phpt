<?php

declare(strict_types=1);

use App\Model\RockPaperScissors\GameFacade;
use App\Model\RockPaperScissors\GameResolver;
use App\Model\RockPaperScissors\Value\GameRecord;
use App\Model\RockPaperScissors\Value\WaitingRoom;
use Tester\Assert;
use Tests\Support\DuelScenarios;
use Tests\Support\TestDatabase;

require __DIR__ . '/../../bootstrap.php';

function facade(): GameFacade
{
    return new GameFacade(TestDatabase::create(), new GameResolver());
}

test('reload: second join of the same player is not an arrival', function (): void {
    $facade = facade();
    Assert::true($facade->join('r1', 'a', 'Alice', 'p1'));
    Assert::false($facade->join('r1', 'a', 'Alice', 'p2'));
});

test('stale beacon from the previous page does not remove the player', function (): void {
    $facade = facade();
    $facade->join('r1', 'a', 'Alice', 'p1');
    $facade->join('r1', 'a', 'Alice', 'p2');
    Assert::false($facade->leave('r1', 'a', 'p1'));
    Assert::true($facade->exists('r1'));
    Assert::true($facade->leave('r1', 'a', 'p2'));
    Assert::false($facade->exists('r1'));
});

test('waiting rooms list rooms with exactly one player, oldest first', function (): void {
    $facade = facade();
    $facade->join('r1', 'a', 'Alice', 'p1');
    $facade->join('r2', 'b', 'Bob', 'p2');
    $facade->join('r2', 'c', 'Carol', 'p3');
    Assert::equal([new WaitingRoom('r1', 'Alice', 'a')], $facade->waitingRooms());
});

test('cleanRooms(-1) removes every presence, keeps the history', function (): void {
    $facade = facade();
    $facade->join('r1', 'a', 'Alice', 'p1');
    $facade->join('r1', 'b', 'Bob', 'p2');
    $facade->record(new GameRecord('r1', 'a', 'Alice', 'rock', 1));
    Assert::same(2, $facade->cleanRooms(-1));
    Assert::false($facade->exists('r1'));
    Assert::same(1, $facade->round('r1', 'a'));
});

test('duel scenarios', function (): void {
    foreach (DuelScenarios::all() as $name => $scenario) {
        $database = TestDatabase::create();
        $facade = new GameFacade($database, new GameResolver());
        $joinedAt = 1000;
        foreach ($scenario['players'] as $userId => $username) {
            $facade->join('r1', $userId, $username, "page-{$userId}");
            // distinct arrival times: "last arrival" must not depend on the clock second
            $database->table('room_players')->where('userId', $userId)->update(['joinedAt' => $joinedAt++]);
        }
        foreach ($scenario['moves'] as [$userId, $hand, $round]) {
            $facade->record(new GameRecord('r1', $userId, $scenario['players'][$userId], $hand, $round));
        }
        Assert::equal($scenario['expected'], $facade->duelState('r1', $scenario['viewer']), $name);
    }
});
