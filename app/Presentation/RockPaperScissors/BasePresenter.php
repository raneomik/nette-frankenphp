<?php

declare(strict_types=1);

namespace App\Presentation\RockPaperScissors;

use App\Model\Game\Engine\GamePlay;
use App\Model\Game\Engine\IllegalMove;
use App\Model\Game\Engine\Move;
use App\Model\Game\RockPaperScissors\Enum\Hand;
use App\Model\Game\RockPaperScissors\RockPaperScissorsEngine;
use App\Model\Game\RockPaperScissors\Value\DuelState;
use App\Model\Game\Room\RoomFacade;
use App\Model\Game\Room\WaitingRoom;
use App\Model\Service\Messenger;
use App\Model\Service\Randomiser;
use App\Model\Service\RateLimiter;
use App\Presentation\Accessory\Localized;
use App\Presentation\RockPaperScissors\TemplateData\GameTemplate;
use Nette;
use Nette\Application\Attributes\Requires;
use Nette\DI\Attributes\Inject;
use Nette\Security\SimpleIdentity;
use Raneomik\NettePWA\Push\Notification;
use Raneomik\NettePWA\Push\PushSender;
use Tracy\Debugger;

/**
 * @property GameTemplate $template
 */
final class BasePresenter extends Nette\Application\UI\Presenter
{
    use Localized;

    #[Inject]
    public GamePlay $gamePlay;

    #[Inject]
    public RockPaperScissorsEngine $engine;

    #[Inject]
    public RoomFacade $rooms;

    #[Inject]
    public Randomiser $randomiser;

    #[Inject]
    public Messenger $messenger;

    #[Inject]
    public PushSender $push;

    #[Inject]
    public RateLimiter $rateLimiter;

    private const string Game = 'rps';

    /**
     * new room ids handed out by the lobby to this visitor, kept in the session: only those can
     * create a room, any other unknown id is refused (no made-up rooms, no rooms resurrected from an old link)
     */
    private const string NewRoomsSection = 'rps.newRooms';

    /**
     * rooms a visitor may have pending at once (lobby open in several tabs), the oldest are dropped
     */
    private const int NewRoomsKept = 5;

    /**
     * an issued id stays valid that long: its creator can come back to it while it is empty
     */
    private const string NewRoomTtl = '1 hour';

    /**
     * same shape as the router mask and TopicAccess (room/<id>): the generic route
     * (/rock-paper-scissors.base/game?room=…) and signal parameters bypass the router mask
     */
    private const string RoomId = '~^[A-Za-z0-9-]{1,64}$~D';

    protected function startup(): void
    {
        parent::startup();

        $room = $this->getParameter('room');
        if (null !== $room && (! \is_string($room) || 1 !== preg_match(self::RoomId, $room))) {
            $this->error('Unknown room');
        }

        if (! $this->getUser()->isLoggedIn()) {
            $this->getUser()->login(new SimpleIdentity(
                $this->randomiser->id(),
                ['player'],
                [
                    'username' => $this->randomiser->username(),
                ],
            ));
        }

        if (0 < $this->rooms->cleanRooms()) { // abandoned rooms (beacon lost) leave the lobby list too
            $this->refreshWaitingRoomList();
        }

        $this->me = $this->getUser();
    }

    private string $room;

    private Nette\Security\User $me;

    public function actionDefault(string $room = 'lobby'): void
    {
        $this->refreshWaitingRoomList();

        $this->room = $room;
        $this->template->newRoom = $this->issueNewRoom();
    }

    public function renderDefault(): void
    {
        $this->template->initData();
        $this->template->room = $this->room;

        // rendered before the leave beacon of the game page just left: never list my own room(s)
        $this->template->rooms = array_values(array_filter(
            $this->template->rooms,
            fn(WaitingRoom $waitingRoom): bool => $waitingRoom->userId !== (string) $this->me->id,
        ));
    }

    /**
     * shared links (invite, push) carry no language: each visitor lands in their own
     */
    public function actionJoin(string $room): void
    {
        $this->redirect('game', [
            'room' => $room,
            'locale' => $this->preferredLocale(),
        ]);
    }

    public function actionGame(string $room): void
    {
        if (null !== $this->getSignal()) { // signals (play! via ajax or not, leave! via beacon) come through here too: only opening the page counts as an arrival
            return;
        }

        if (! $this->rooms->exists($room, self::Game)) {
            $this->rateLimiter->enforce('new-room', 10, 600); // before anything is written

            if (! $this->mayCreate($room)) {
                $this->flashMessage($this->translate('game.roomGone'), 'warning');
                $this->redirect('default', [
                    'room' => null,
                ]);
            }
        }

        $this->room = $room;
        $myId = (string) $this->me->id;
        $this->template->pageId = $this->randomiser->id();

        // an invite link pasted in a chat app is fetched by its preview bot: it gets the page (Open Graph tags)
        // without joining, or it would take the seat and never leave (no JS, no leave! beacon)
        if ($this->isLinkPreview()) {
            return;
        }

        $arrived = $this->rooms->join($room, self::Game, $myId, $this->username(), $this->template->pageId);
        if (! $arrived) { // reload: already in the room, nothing new for the opponent
            return;
        }

        $opponent = $this->rooms->opponent($room, $myId);

        // the waiting player may have closed the tab: Mercure would not reach them
        $opponent && $this->notifyJoined($opponent->userId, $room);

        $this->refreshWaitingRoomList();
    }

    public function renderGame(): void
    {
        $this->template->initData();
        $this->template->room = $this->room;

        $this->template->duelState ??= $this->engine->view($this->gamePlay->state($this->engine, $this->room), (string) $this->me->id); // already set by handlePlay in solo mode
    }

    public function formatTemplateClass(): string
    {
        return GameTemplate::class;
    }

    /**
     * called by sendBeacon when the page closes: leave the room and the opponent goes back to waiting
     */
    public function handleLeave(string $room, string $page): void
    {
        $myId = (string) $this->me->id;

        $this->rooms->leave($room, $myId, $page)
            && $this->messenger->toOthers($room, $myId, __DIR__ . '/template/left.stream.latte', [
                'player' => $this->username(),
                'state' => new DuelState(), // as seen by the one who stays
            ]);

        $this->refreshWaitingRoomList();

        $this->terminate();
    }

    #[Requires(methods: 'POST')]
    public function handlePlay(string $hand, string $room): void
    {
        $this->rateLimiter->enforce('play', 60, 60); // every move is a row: two sessions alternating could fill the database

        $this->room = $room;
        $move = Hand::tryFrom($hand) ?? $this->error('Unknown hand');
        $me = $this->getUser();
        $myId = (string) $me->id;

        $opponent = $this->rooms->opponent($room, $myId);

        // solo while waiting for an opponent: the computer draws a hand, nothing is stored (no rounds or score to mix with the future duel)
        if (null === $opponent) {
            $this->template->duelState = $this->engine->solo($move, $this->translate('game.computer'));
            $this->redrawControl('opponent');

            $this->isAjax() || $this->redirect('this'); // shortcut: without JS, the redirect loses the solo result; it should go through the session
            return;
        }

        try {
            $state = $this->gamePlay->play($this->engine, $room, $myId, new Move('hand', [
                'hand' => $move->value,
            ]));
        } catch (IllegalMove $illegalMove) { // e.g. one move per round: wait until the opponent has played the current round
            $this->flashMessage($this->translate($illegalMove->translationKey), 'warning');
            $this->redrawControl('toasts');

            $this->isAjax() || $this->redirect('this');
            return;
        }

        $this->rooms->join($room, self::Game, $myId, $this->username()); // refreshes joinedAt: an active player is not stale for cleanRooms

        // to the others: "X played" + their opponent card from their side
        $this->messenger->toOthers($room, $myId, __DIR__ . '/template/played.stream.latte', [
            'player' => $this->username(),
            'availableHands' => Hand::cases(),
            'state' => $this->engine->view($state, $opponent->userId),
        ]);

        // local: confirmation for me only + my opponent card (hand revealed if the round is complete)
        $this->flashMessage($this->translate('game.moveIn'), 'success');
        $this->redrawControl('toasts');
        $this->redrawControl('opponent');

        $this->isAjax() || $this->redirect('this'); // without JS: Post/Redirect/Get, the signal URL does not stay in the address bar
    }

    #[Requires(methods: 'POST')]
    public function handleCleanAll(): void
    {
        Debugger::$productionMode && $this->error();

        $this->rooms->cleanRooms(-1);
        $this->refreshWaitingRoomList();

        $this->redirect('this');
    }

    /**
     * never throws: a push failure must not break the arrival in the room
     */
    private function notifyJoined(string $playerId, string $room): void
    {
        $this->messenger->toOthers($room, (string) $this->me->id, __DIR__ . '/template/joined.stream.latte', [
            'player' => $this->username(),
            'availableHands' => Hand::cases(),
            'state' => $this->engine->view($this->gamePlay->state($this->engine, $room), $playerId), // as seen by the opponent
        ]);

        try {
            $failures = $this->push->send(
                "player/{$playerId}",
                fn (string $locale): Notification => new Notification(
                    $this->translate(
                        'game.playerJoined',
                        [
                            'username' => $this->username(),
                        ],
                        locale: $locale,
                    ),
                    $this->translate(
                        'game.notification',
                        locale: $locale,
                    ),
                    $this->link('//join', [
                        'room' => $room,
                        'locale' => null,
                    ]),
                )
            );

            foreach ($failures as $failure) {
                Debugger::log("Web push failed: {$failure->getReason()}", Debugger::WARNING);
            }
        } catch (\Throwable $e) {
            Debugger::log($e, Debugger::EXCEPTION);
        }
    }

    /**
     * shortcut: by User-Agent, the bots that fetch shared links (chat apps, social networks, search engines);
     * a bot that hides behind a browser User-Agent still joins, and is cleaned up with the stale presences
     */
    private function isLinkPreview(): bool
    {
        return 1 === preg_match(
            '~bot\b|crawl|spider|slurp|preview|facebookexternalhit|whatsapp|slack|discord|telegram|skype|embedly|iframely|vkshare|pinterest|linkedin|mastodon|bluesky|headless~i',
            (string) $this->getHttpRequest()->getHeader('User-Agent'),
        );
    }

    private function issueNewRoom(): string
    {
        $room = $this->randomiser->id();
        $section = $this->getSession(self::NewRoomsSection);

        /** @var array<string, int> $rooms id => expiry */
        $rooms = array_filter((array) $section->get('rooms'), static fn (mixed $expiry): bool => \is_int($expiry) && time() < $expiry);
        $rooms[$room] = new \DateTimeImmutable('+' . self::NewRoomTtl)->getTimestamp();

        $section->set('rooms', \array_slice($rooms, -self::NewRoomsKept, preserve_keys: true));

        return $room;
    }

    /**
     * the id was issued to this visitor by the lobby and has not expired; not consumed on use:
     * the creator who left their room empty can still reopen it until it expires
     */
    private function mayCreate(string $room): bool
    {
        $expiry = ((array) $this->getSession(self::NewRoomsSection)->get('rooms'))[$room] ?? null;

        return \is_int($expiry) && time() < $expiry;
    }

    private function username(): string
    {
        $identity = $this->me->getIdentity();
        \assert($identity instanceof SimpleIdentity); // startup() logs every visitor in

        return (string) $identity->username;
    }

    private function refreshWaitingRoomList(): void
    {
        $this->template->rooms = $this->rooms->waitingRooms(self::Game, 2);

        $this->messenger->toAll('lobby', __DIR__ . '/template/waitingRooms.stream.latte', [
            'rooms' => $this->template->rooms,
        ]);
    }
}
