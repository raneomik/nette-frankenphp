<?php

/**
 * TEST: tic-tac-toe engine through GamePlay (events stored in SQLite)
 */

declare(strict_types=1);

use App\Model\Game\Engine\EventStore;
use App\Model\Game\Engine\GamePlay;
use App\Model\Game\Engine\IllegalMove;
use App\Model\Game\Engine\Move;
use App\Model\Game\RockPaperScissors\Enum\Result;
use App\Model\Game\Room\RoomFacade;
use App\Model\Game\TicTacToe\TicTacToeEngine;
use App\Model\Game\TicTacToe\Value\TicTacToeView;
use Tester\Assert;
use Tests\Support\TestDatabase;

require __DIR__ . '/../../bootstrap.php';

/**
 * @param array<string, string> $players userId => username, in arrival order
 * @return array{GamePlay, EventStore, RoomFacade}
 */
function room(array $players): array
{
    $database = TestDatabase::create();
    $rooms = new RoomFacade($database);
    $joinedAt = 1000;
    foreach ($players as $userId => $username) {
        $rooms->join('r1', 'tic-tac-toe', $userId, $username, "page-{$userId}");
        $database->table('room_players')->where('userId', $userId)->update(['joinedAt' => $joinedAt++]);
    }

    return [new GamePlay($database, $store = new EventStore($database), $rooms), $store, $rooms];
}

function mark(int $cell): Move
{
    return new Move('mark', ['cell' => $cell]);
}

function refused(callable $move, string $key): void
{
    $e = Assert::exception($move, IllegalMove::class);
    Assert::same($key, $e->translationKey);
}

/**
 * plays [[userId, cell], ...] in order
 * @param list<array{string, int}> $moves
 */
function play(GamePlay $gamePlay, TicTacToeEngine $engine, array $moves): void
{
    foreach ($moves as [$userId, $cell]) {
        $gamePlay->play($engine, 'r1', $userId, mark($cell));
    }
}

function viewOf(GamePlay $gamePlay, TicTacToeEngine $engine, string $viewerId): TicTacToeView
{
    return $engine->view($gamePlay->state($engine, 'r1'), $viewerId);
}

const Duo = ['a' => 'Alice', 'b' => 'Bob'];

test('first to mark is X and starts, turns alternate', function (): void {
    $engine = new TicTacToeEngine();
    [$gamePlay, $store] = room(Duo);
    play($gamePlay, $engine, [['a', 4]]);

    Assert::same('X', viewOf($gamePlay, $engine, 'a')->mySymbol);
    $bob = viewOf($gamePlay, $engine, 'b');
    Assert::same('O', $bob->mySymbol);
    Assert::true($bob->myTurn);
    Assert::same('X', $bob->cells[4]);

    // double click / second tab: refused, nothing written
    refused(fn () => $gamePlay->play($engine, 'r1', 'a', mark(0)), 'tictactoe.notYourTurn');
    Assert::count(1, $store->load('r1'));
});

test('taken cell is refused', function (): void {
    $engine = new TicTacToeEngine();
    [$gamePlay] = room(Duo);
    play($gamePlay, $engine, [['a', 4]]);
    refused(fn () => $gamePlay->play($engine, 'r1', 'b', mark(4)), 'tictactoe.taken');
});

test('the 8 lines win', function (): void {
    $engine = new TicTacToeEngine();
    foreach ([[0, 1, 2], [3, 4, 5], [6, 7, 8], [0, 3, 6], [1, 4, 7], [2, 5, 8], [0, 4, 8], [2, 4, 6]] as $line) {
        [$gamePlay] = room(Duo);
        [$o1, $o2] = array_values(array_diff(range(0, 8), $line));
        play($gamePlay, $engine, [['a', $line[0]], ['b', $o1], ['a', $line[1]], ['b', $o2], ['a', $line[2]]]);

        $alice = viewOf($gamePlay, $engine, 'a');
        Assert::same(Result::Win, $alice->outcome, implode(',', $line));
        Assert::same($line, $alice->winningLine);
        Assert::same(Result::Lose, viewOf($gamePlay, $engine, 'b')->outcome);
        Assert::true($engine->isOver($gamePlay->state($engine, 'r1')));
        refused(fn () => $gamePlay->play($engine, 'r1', 'b', mark($o1 === 8 ? 7 : 8)), 'tictactoe.over');
    }
});

test('full board without line is a draw', function (): void {
    $engine = new TicTacToeEngine();
    [$gamePlay] = room(Duo);
    play($gamePlay, $engine, [['a', 0], ['b', 1], ['a', 2], ['b', 4], ['a', 3], ['b', 6], ['a', 7], ['b', 8], ['a', 5]]);

    $alice = viewOf($gamePlay, $engine, 'a');
    Assert::same(Result::Draw, $alice->outcome);
    Assert::same([], $alice->winningLine);
    Assert::true($alice->canRematch);
});

test('rematch: O of the previous match starts, score counts', function (): void {
    $engine = new TicTacToeEngine();
    [$gamePlay, $store] = room(Duo);
    play($gamePlay, $engine, [['a', 0], ['b', 3], ['a', 1], ['b', 4], ['a', 2]]);

    $gamePlay->play($engine, 'r1', 'b', new Move('rematch'));
    $started = array_last($store->load('r1'));
    Assert::same('matchStarted', $started?->type);
    Assert::same(2, $started->matchNumber);
    Assert::same(array_fill(0, 9, null), viewOf($gamePlay, $engine, 'a')->cells);

    refused(fn () => $gamePlay->play($engine, 'r1', 'a', mark(4)), 'tictactoe.notYourTurn');
    play($gamePlay, $engine, [['b', 4]]);
    Assert::same('X', viewOf($gamePlay, $engine, 'b')->mySymbol);

    $alice = viewOf($gamePlay, $engine, 'a');
    Assert::same(1, $alice->myScore);
    Assert::same(0, $alice->theirScore);
});

test('rematch refused while the match runs', function (): void {
    $engine = new TicTacToeEngine();
    [$gamePlay] = room(Duo);
    play($gamePlay, $engine, [['a', 0]]);
    refused(fn () => $gamePlay->play($engine, 'r1', 'b', new Move('rematch')), 'tictactoe.noRematch');
});

test('spectator cannot play nor rematch', function (): void {
    $engine = new TicTacToeEngine();
    [$gamePlay] = room(Duo + ['c' => 'Carol']);
    play($gamePlay, $engine, [['a', 0], ['b', 3]]);
    refused(fn () => $gamePlay->play($engine, 'r1', 'c', mark(5)), 'tictactoe.spectator');

    play($gamePlay, $engine, [['a', 1], ['b', 4], ['a', 2]]);
    refused(fn () => $gamePlay->play($engine, 'r1', 'c', new Move('rematch')), 'tictactoe.noRematch');

    $carol = viewOf($gamePlay, $engine, 'c');
    Assert::true($carol->spectator);
    Assert::null($carol->mySymbol);
    Assert::false($carol->myTurn);
});

test('before the first mark, a third arrival cannot take a seat', function (): void {
    $engine = new TicTacToeEngine();
    [$gamePlay] = room(Duo + ['c' => 'Carol']);
    refused(fn () => $gamePlay->play($engine, 'r1', 'c', mark(0)), 'tictactoe.spectator');
});
