<?php

declare(strict_types=1);

use App\Model\Game\Room\Player;
use App\Model\Game\Room\RoomFacade;
use App\Model\Game\Room\WaitingRoom;
use Tester\Assert;
use Tests\Support\TestDatabase;

require __DIR__ . '/../../bootstrap.php';

test('reload: second join of the same player is not an arrival', function (): void {
    $rooms = new RoomFacade(TestDatabase::create());
    Assert::true($rooms->join('r1', 'a', 'Alice', 'p1'));
    Assert::false($rooms->join('r1', 'a', 'Alice', 'p2'));
});

test('stale beacon from the previous page does not remove the player', function (): void {
    $rooms = new RoomFacade(TestDatabase::create());
    $rooms->join('r1', 'a', 'Alice', 'p1');
    $rooms->join('r1', 'a', 'Alice', 'p2');
    Assert::false($rooms->leave('r1', 'a', 'p1'));
    Assert::true($rooms->exists('r1'));
    Assert::true($rooms->leave('r1', 'a', 'p2'));
    Assert::false($rooms->exists('r1'));
});

test('waiting rooms list rooms with exactly one player, oldest first', function (): void {
    $rooms = new RoomFacade(TestDatabase::create());
    $rooms->join('r1', 'a', 'Alice', 'p1');
    $rooms->join('r2', 'b', 'Bob', 'p2');
    $rooms->join('r2', 'c', 'Carol', 'p3');
    Assert::equal([new WaitingRoom('r1', 'Alice', 'a')], $rooms->waitingRooms());
});

test('cleanRooms(-1) removes every presence', function (): void {
    $rooms = new RoomFacade(TestDatabase::create());
    $rooms->join('r1', 'a', 'Alice', 'p1');
    $rooms->join('r1', 'b', 'Bob', 'p2');
    Assert::same(2, $rooms->cleanRooms(-1));
    Assert::false($rooms->exists('r1'));
});

test('players() returns arrival order', function (): void {
    $database = TestDatabase::create();
    $rooms = new RoomFacade($database);
    $rooms->join('r1', 'b', 'Bob', 'p1');
    $rooms->join('r1', 'a', 'Alice', 'p2');
    $database->table('room_players')->where('userId', 'b')->update(['joinedAt' => 2000]);
    $database->table('room_players')->where('userId', 'a')->update(['joinedAt' => 1000]);
    Assert::equal([new Player('a', 'Alice', 1000), new Player('b', 'Bob', 2000)], $rooms->players('r1'));
});

test('opponent() is the last other arrival', function (): void {
    $database = TestDatabase::create();
    $rooms = new RoomFacade($database);
    foreach (['a' => 'Alice', 'b' => 'Bob', 'c' => 'Carol'] as $userId => $username) {
        $rooms->join('r1', $userId, $username, "p-{$userId}");
    }
    $database->table('room_players')->where('userId', 'a')->update(['joinedAt' => 1000]);
    $database->table('room_players')->where('userId', 'b')->update(['joinedAt' => 2000]);
    $database->table('room_players')->where('userId', 'c')->update(['joinedAt' => 3000]);
    Assert::equal(new Player('c', 'Carol', 3000), $rooms->opponent('r1', 'a'));
    Assert::equal(new Player('b', 'Bob', 2000), $rooms->opponent('r1', 'c'));
    Assert::null($rooms->opponent('r2', 'a'));
});
