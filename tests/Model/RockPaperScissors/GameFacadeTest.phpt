<?php

declare(strict_types=1);

use App\Model\Game\Room\RoomFacade;
use App\Model\RockPaperScissors\GameFacade;
use App\Model\RockPaperScissors\GameResolver;
use App\Model\RockPaperScissors\Value\GameRecord;
use Tester\Assert;
use Tests\Support\DuelScenarios;
use Tests\Support\TestDatabase;

require __DIR__ . '/../../bootstrap.php';

test('cleanRooms keeps the move history', function (): void {
    $database = TestDatabase::create();
    $rooms = new RoomFacade($database);
    $facade = new GameFacade($database, new GameResolver(), $rooms);
    $rooms->join('r1', 'rps', 'a', 'Alice', 'p1');
    $facade->record(new GameRecord('r1', 'a', 'Alice', 'rock', 1));
    $rooms->cleanRooms(-1);
    Assert::same(1, $facade->round('r1', 'a'));
});

test('duel scenarios', function (): void {
    foreach (DuelScenarios::all() as $name => $scenario) {
        $database = TestDatabase::create();
        $rooms = new RoomFacade($database);
        $facade = new GameFacade($database, new GameResolver(), $rooms);
        $joinedAt = 1000;
        foreach ($scenario['players'] as $userId => $username) {
            $rooms->join('r1', 'rps', $userId, $username, "page-{$userId}");
            // distinct arrival times: "last arrival" must not depend on the clock second
            $database->table('room_players')->where('userId', $userId)->update(['joinedAt' => $joinedAt++]);
        }
        foreach ($scenario['moves'] as [$userId, $hand, $round]) {
            $facade->record(new GameRecord('r1', $userId, $scenario['players'][$userId], $hand, $round));
        }
        Assert::equal($scenario['expected'], $facade->duelState('r1', $scenario['viewer']), $name);
    }
});
