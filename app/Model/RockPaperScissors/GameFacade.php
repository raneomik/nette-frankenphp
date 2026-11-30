<?php

namespace App\Model\RockPaperScissors;

use App\Model\Game\Room\RoomFacade;
use App\Model\RockPaperScissors\Enum\Hand;
use App\Model\RockPaperScissors\Value\DuelState;
use App\Model\RockPaperScissors\Value\GameRecord;
use Nette;

final readonly class GameFacade
{
    public function __construct(
        private Nette\Database\Explorer $database,
        private GameResolver $gameResolver,
        private RoomFacade $rooms,
    ) {
    }

    public function record(GameRecord $record): void
    {
        $this->database
            ->table('game_records')
            ->insert((array) $record);
    }

    /**
     * last round played by this player in the room (0 if they have not played yet)
     */
    public function round(string $room, string $userId): int
    {
        return (int) $this->database
            ->table('game_records')
            ->where('room', $room)
            ->where('userId', $userId)
            ->max('round');
    }

    /**
     * Duel state as seen by $viewerId: the opponent, whether they already played the current round, and their hand once the round is complete.
     */
    public function duelState(string $room, string $currentUserId): DuelState
    {
        $opponent = $this->rooms->opponent($room, $currentUserId);
        if (null === $opponent) {
            return $this->gameResolver->resetState();
        }

        $me = $currentUserId;
        $them = $opponent->userId;

        /** @var array<int, array<string, Hand>> $rounds round => [userId => hand] */
        $rounds = [];
        foreach ($this->database
            ->table('game_records')
            ->where('room', $room)
            ->where('userId', [$me, $them]) as $row) {
            $rounds[$row->round][$row->userId] = Hand::from($row->move);
        }

        return $this->gameResolver->resolveDuel(
            $rounds,
            $me,
            $opponent,
            $this->round($room, $me),
            $this->round($room, $them),
        );
    }
}
