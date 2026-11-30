<?php

declare(strict_types=1);

namespace App\Model\Game\Room;

use Nette;

/**
 * room lifecycle shared by every game: presence, existence, lobby, cleanup
 */
final readonly class RoomFacade
{
    public function __construct(
        private Nette\Database\Explorer $database,
    ) {
    }

    /**
     * presence: (re)enters the room; the latest arrival becomes the opponent of the others
     * $pageId = the page that brought the player in (null = plain joinedAt refresh, the page stays the same)
     * @return bool the player was not already in the room (false on page reload)
     */
    public function join(
        string $room,
        string $userId,
        string $username,
        ?string $pageId = null
    ): bool {
        $present = 0 < $this->database
            ->table('room_players')
            ->where('room', $room)
            ->where('userId', $userId)
            ->count();

        $this->database->query(
            <<<'SQL'
            INSERT INTO room_players (room, userId, username, joinedAt, pageId)
            VALUES (?, ?, ?, ?, ?)
            ON CONFLICT (room, userId)
            DO UPDATE SET
                username = excluded.username,
                joinedAt = excluded.joinedAt,
                pageId = COALESCE(excluded.pageId, room_players.pageId)
            SQL
,
            $room,
            $userId,
            $username,
            time(),
            $pageId,
        );

        return false === $present;
    }

    /**
     * leaving from page $pageId; no effect if a more recent page brought the player back in
     * (on reload, the browser loads the new page before sending the old one's beacon)
     * @return bool the player actually left
     */
    public function leave(string $room, string $userId, string $pageId): bool
    {
        return 0 < $this->database->table('room_players')
            ->where('room', $room)->where('userId', $userId)->where('pageId', $pageId)
            ->delete();
    }

    /**
     * a room exists while someone is in it (room_players): once the last presence is gone
     * (leave beacon, cleanRooms), its link no longer opens it; the move history stays
     */
    public function exists(string $room): bool
    {
        return 0 < $this->database
            ->table('room_players')
            ->where('room', $room)
            ->count();
    }

    /**
     * @return list<Player> in arrival order
     */
    public function players(string $room): array
    {
        return array_values(array_map(
            self::player(...),
            $this->database
                ->table('room_players')
                ->where('room', $room)
                ->order('joinedAt ASC')
                ->fetchAll(),
        ));
    }

    /**
     * shortcut: opponent = last other player who entered the room; a departure is not detected and 3+ players are not handled — switch to the Mercure subscriptions API for that
     */
    public function opponent(string $room, string $userId): ?Player
    {
        $row = $this->database
            ->table('room_players')
            ->where('room', $room)
            ->where('userId != ?', $userId)
            ->order('joinedAt DESC')
            ->limit(1)
            ->fetch();

        return null === $row ? null : self::player($row);
    }

    /**
     * @return list<WaitingRoom>
     */
    public function waitingRooms(): array
    {
        return array_map(
            fn($row): WaitingRoom => new WaitingRoom($row['room'], $row['username'], $row['userId']),
            array_values(
                $this->database
                    ->table('room_players')
                    ->select('room, MIN(username) AS username, MIN(userId) AS userId') // single player per room (HAVING): MIN() = that player
                    ->group('room')
                    ->having('COUNT(DISTINCT userId) = 1')
                    ->order('MIN(joinedAt)')
                    ->fetchAll()
            )
        );
    }

    /**
     * Removes stale presences: otherwise a player who left stays "waiting" forever.
     * The move history is kept.
     * shortcut: "stale" = entered more than $ttl seconds ago (joinedAt is refreshed on page open and on each move: a player watching without playing for $ttl seconds is removed); replace with real disconnection via Mercure
     * @return int number of presences removed
     */
    public function cleanRooms(int $ttl = 3600): int
    {
        return $this->database
            ->table('room_players')
            ->where('joinedAt < ?', time() - $ttl)
            ->delete();
    }

    private static function player(Nette\Database\Table\ActiveRow $row): Player
    {
        return new Player($row->userId, $row->username, $row->joinedAt);
    }
}
