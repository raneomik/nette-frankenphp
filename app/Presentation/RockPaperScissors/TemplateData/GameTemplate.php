<?php

declare(strict_types=1);

namespace App\Presentation\RockPaperScissors\TemplateData;

use App\Model\Game\RockPaperScissors\Enum\Hand;
use App\Model\Game\RockPaperScissors\Value\DuelState;
use App\Model\Game\RockPaperScissors\Value\RulesMap;
use App\Model\Game\Room\WaitingRoom;
use Nette;
use Tracy\Debugger;

final class GameTemplate extends Nette\Bridges\ApplicationLatte\Template
{
    public Nette\Security\User $user;

    /**
     * @var list<\stdClass>
     */
    public array $flashes;

    /**
     * @var list<Hand>
     */
    public array $availableHands = [];

    public RulesMap $rulesMap;

    /**
     * @var list<WaitingRoom>
     */
    public array $rooms = [];

    public string $room = 'lobby';

    public string $newRoom = '';

    public string $pageId = ''; // identifies this page for the leave! signal

    // duel: stay empty until the opponent state is read from the database (step 3)
    public DuelState|null $duelState = null;

    public bool $debug = false; // dev-only controls (Clean all)

    public function initData(): void
    {
        $this->debug = ! Debugger::$productionMode;
        $this->availableHands = Hand::cases();
        $this->rulesMap = new RulesMap();
    }
}
