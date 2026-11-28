<?php

declare(strict_types=1);

namespace App\Game\Games\Battleships;

use App\Game\Core\Model\Board;
use App\Game\Core\Model\GameState;
use App\Game\Core\Model\GameStatus;
use App\Game\Core\Model\Player;
use App\Game\Core\Model\Token;
use App\Game\Core\View\BoardViews;
use App\Game\Core\View\PlayerViews;

final readonly class GameRenderer
{
    /** @var int ms between two diagonals popping up in the end-of-game reveal */
    private const int REVEAL_STAGGER_MS = 35;

    public function __construct(private GameRules $rules)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function buildView(GameState $state, ?string $viewerId): array
    {
        $running = GameStatus::Running === $state->status;
        $finished = GameStatus::Finished === $state->status;
        $phase = $state->data['phase'];
        $myTurn = $state->isViewersTurn($viewerId);
        $totalCells = $state->data['totalCells'];

        $players = PlayerViews::build($state, static fn (Player $player): array => [
            'ready' => $state->data['ready'][$player->id],
            'hits' => \count($state->data['hits'][$player->id]),
            'totalCells' => $totalCells,
            'current' => 'battle' === $state->data['phase'] && $state->currentPlayer()->id === $player->id,
        ]);

        $isPlayer = null !== $viewerId && isset($state->data['fleets'][$viewerId]);
        $interactive = 'placing' === $phase && $isPlayer && $running && !($state->data['ready'][$viewerId] ?? true);
        $ownFleet = $isPlayer ? $this->fleetBoardView($state, $viewerId, $interactive) : null;

        $battle = 'battle' === $phase && $isPlayer;
        $targetGrid = $battle ? $this->targetBoardView($state, $viewerId, $myTurn && $running, $finished) : null;

        $placing = null;
        if ('placing' === $phase && $isPlayer) {
            $placing = $this->placingView($state, $viewerId);
        }

        $opponent = $battle ? $this->opponent($state, $viewerId) : null;

        return [
            'phase' => $phase,
            'running' => $running,
            'finished' => $finished,
            'myTurn' => $myTurn,
            'players' => $players,
            'ownFleet' => $ownFleet,
            'targetGrid' => $targetGrid,
            'placing' => $placing,
            'lastShot' => null !== $opponent ? $this->lastShotView($state, $viewerId, $opponent) : null,
            'ownShips' => $battle ? $this->shipsView($state, $viewerId) : null,
            'enemyShips' => null !== $opponent ? $this->shipsView($state, $opponent->id) : null,
            'revealed' => $targetGrid['revealed'] ?? false,
        ];
    }

    /**
     * @return array{n: int, mine: bool, result: string, shape: ?string, opponent: string}|null
     */
    private function lastShotView(GameState $state, string $viewerId, Player $opponent): ?array
    {
        $shot = $state->data['lastShot'] ?? null;
        if (null === $shot) {
            return null;
        }

        return [
            'n' => $shot['n'],
            'mine' => $shot['by'] === $viewerId,
            'result' => $shot['result'],
            'shape' => $this->shapeOf($state, $shot['ship']),
            'opponent' => $opponent->nickname,
        ];
    }

    /**
     * The fleet of $ownerId as a status tray: one entry per ship, sunk or afloat.
     *
     * @return list<array{shape: string, cells: list<array{0: int, 1: int}>, sunk: bool, justSunk: bool}>
     */
    private function shipsView(GameState $state, string $ownerId): array
    {
        $sunk = $this->sunkShips($state, $ownerId);
        $lastShot = $state->data['lastShot'] ?? null;
        $justSunk = null !== $lastShot && 'sunk' === $lastShot['result'] && $lastShot['by'] !== $ownerId ? $lastShot['ship'] : null;

        $ships = [];
        foreach ($state->data['shapePool'] as $index => $shape) {
            $shipId = 's'.$index;
            $ships[] = [
                'shape' => $shape,
                'cells' => $this->rules->orientations($shape)[0],
                'sunk' => isset($sunk[$shipId]),
                'justSunk' => $justSunk === $shipId,
            ];
        }

        return $ships;
    }

    /**
     * @return array<string, true> ship id => true for every ship of $ownerId's fleet that is fully hit
     */
    private function sunkShips(GameState $state, string $ownerId): array
    {
        /** @var Board $fleet */
        $fleet = $state->data['fleets'][$ownerId];
        $hits = array_fill_keys($state->data['hits'][$ownerId], true);

        $seen = [];
        $afloat = [];
        foreach ($fleet->tokens() as ['x' => $x, 'y' => $y, 'token' => $token]) {
            $seen[$token->variant] = true;
            if (!isset($hits["$x:$y"])) {
                $afloat[$token->variant] = true;
            }
        }

        return array_diff_key($seen, $afloat);
    }

    private function shapeOf(GameState $state, ?string $shipId): ?string
    {
        if (null === $shipId) {
            return null;
        }

        return $state->data['shapePool'][(int) substr($shipId, 1)] ?? null;
    }

    /**
     * CSS animation classes for a cell touched by the most recent shot. Only the
     * shot that just landed carries them, so a morph leaves older cells alone.
     *
     * @param array<string, mixed>|null $lastShot
     */
    private function shotAnimation(?array $lastShot, string $shooterId, int $x, int $y, ?string $shipId): string
    {
        if (null === $lastShot || $lastShot['by'] !== $shooterId) {
            return '';
        }

        $isTarget = $lastShot['x'] === $x && $lastShot['y'] === $y;
        if ('sunk' === $lastShot['result'] && null !== $shipId && $shipId === $lastShot['ship']) {
            return 'anim-sink'.($isTarget ? ' last-shot' : '');
        }
        if (!$isTarget) {
            return '';
        }

        return ('miss' === $lastShot['result'] ? 'anim-splash' : 'anim-hit').' last-shot';
    }

    /**
     * @return array<string, mixed>
     */
    private function placingView(GameState $state, string $viewerId): array
    {
        /** @var Board $fleet */
        $fleet = $state->data['fleets'][$viewerId];
        $pool = $state->data['shapePool'];
        $placedSet = $state->data['placed'][$viewerId];

        $poolView = [];
        $shapesCatalog = [];
        foreach ($pool as $index => $shape) {
            $placed = isset($placedSet[$index]);
            $poolView[] = ['index' => $index, 'shape' => $shape, 'placed' => $placed];
            if (!isset($shapesCatalog[$shape])) {
                $shapesCatalog[$shape] = $this->rules->orientations($shape);
            }
        }

        $occupied = [];
        foreach ($fleet->tokens() as ['x' => $x, 'y' => $y]) {
            $occupied[] = "$x:$y";
        }

        return [
            'ready' => $state->data['ready'][$viewerId],
            'pool' => $poolView,
            'shapes' => $shapesCatalog,
            'occupied' => $occupied,
            'remaining' => \count($pool) - \count($placedSet),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fleetBoardView(GameState $state, string $viewerId, bool $interactive): array
    {
        /** @var Board $fleet */
        $fleet = $state->data['fleets'][$viewerId];
        $hits = array_fill_keys($state->data['hits'][$viewerId], true);

        $battle = 'battle' === $state->data['phase'];
        $opponentId = $battle ? $this->opponent($state, $viewerId)->id : null;
        /** @var Board|null $incoming the opponent's shots - they land on this board */
        $incoming = null !== $opponentId ? $state->data['shots'][$opponentId] : null;
        $sunk = $battle ? $this->sunkShips($state, $viewerId) : [];
        $lastShot = $battle ? ($state->data['lastShot'] ?? null) : null;

        $cells = [];
        foreach (BoardViews::grid($fleet, static fn (int $x, int $y, ?Token $token): array => ['x' => $x, 'y' => $y, 'token' => $token]) as $row) {
            foreach ($row as ['x' => $x, 'y' => $y, 'token' => $token]) {
                if (null === $token && $interactive) {
                    $cells[] = [
                        'class' => 'cursor-pointer grid size-8 place-items-center rounded-sm bg-softblue-50 transition touch-none sm:size-12',
                        'attr' => [
                            'data-battleships--placement-target' => 'cell',
                            'data-x' => $x,
                            'data-y' => $y,
                            'data-action' => 'pointerenter->battleships--placement#hover pointermove->battleships--placement#hover pointerleave->battleships--placement#leave click->battleships--placement#place',
                        ],
                    ];
                    continue;
                }

                $anim = null !== $opponentId ? $this->shotAnimation($lastShot, $opponentId, $x, $y, $token?->variant) : '';

                if (null === $token) {
                    $missed = null !== $incoming && null !== $incoming->get($x, $y);
                    $cells[] = [
                        'class' => 'grid size-8 place-items-center rounded-sm bg-softblue-50/60 sm:size-12 '.$anim,
                        'token' => $missed ? self::missMarker('size-2.5 sm:size-3.5', '' !== $anim) : null,
                    ];
                    continue;
                }

                $hit = isset($hits["$x:$y"]);
                $isSunk = isset($sunk[$token->variant]);
                $cells[] = [
                    'class' => 'grid size-8 place-items-center rounded-sm sm:size-12 '.($isSunk ? 'bg-terracotta-200' : 'bg-white shadow-soft').' '.$anim,
                    'token' => [
                        'outer' => $isSunk ? '#a89f92' : $token->outerColor,
                        'center' => $isSunk ? null : $token->centerColor,
                        'centerSize' => 45,
                        'size' => 'size-7 sm:size-9',
                        'icon' => $hit ? 'x' : null,
                        'symbolColor' => '#ffffff',
                        'shadow' => !$isSunk,
                        'class' => trim(($hit && !$isSunk ? 'ring-2 ring-terracotta-500' : '').('' !== $anim ? ' anim-pop' : '')),
                    ],
                ];
            }
        }

        return ['cols' => $fleet->width, 'rows' => $fleet->height, 'class' => 'grid gap-0.5 rounded-2xl bg-warmgray-500/50 p-2', 'cells' => $cells];
    }

    /**
     * @return array<string, mixed>
     */
    private function targetBoardView(GameState $state, string $viewerId, bool $interactive, bool $reveal): array
    {
        $opponent = $this->opponent($state, $viewerId);
        /** @var Board $fleet */
        $fleet = $state->data['fleets'][$opponent->id];
        /** @var Board $shots */
        $shots = $state->data['shots'][$viewerId];
        $sunk = $this->sunkShips($state, $opponent->id);
        $lastShot = $state->data['lastShot'] ?? null;
        $revealed = false;

        $cells = [];
        foreach (BoardViews::grid($shots, static fn (int $x, int $y, ?Token $token): array => ['x' => $x, 'y' => $y, 'token' => $token]) as $row) {
            foreach ($row as ['x' => $x, 'y' => $y, 'token' => $marker]) {
                $ship = $fleet->get($x, $y);

                if (null === $marker) {
                    if ($reveal && null !== $ship) {
                        // game over: show where the surviving enemy ships were hiding
                        $revealed = true;
                        $cells[] = [
                            'class' => 'anim-reveal grid size-6 place-items-center rounded-sm bg-sunny-100 sm:size-8',
                            'style' => 'animation-delay: '.(($x + $y) * self::REVEAL_STAGGER_MS).'ms',
                            'token' => [
                                'outer' => $ship->outerColor,
                                'center' => $ship->centerColor,
                                'centerSize' => 45,
                                'size' => 'size-4 sm:size-6',
                                'shadow' => false,
                            ],
                        ];
                        continue;
                    }

                    $cells[] = $interactive
                        ? [
                            'form' => [
                                'fields' => ['action' => 'fire', 'x' => $x, 'y' => $y],
                                'buttonClass' => 'cursor-pointer grid size-6 place-items-center rounded-sm bg-softblue-50 transition hover:scale-110 hover:bg-softblue-100 sm:size-8',
                                'template' => ['shape' => 'plain', 'symbol' => '•', 'symbolColor' => 'var(--color-warmgray-300)', 'class' => 'anim-pop text-lg'],
                            ],
                        ]
                        : ['class' => 'grid size-6 place-items-center rounded-sm bg-softblue-50/60 sm:size-8'];
                    continue;
                }

                $anim = $this->shotAnimation($lastShot, $viewerId, $x, $y, $ship?->variant);

                if ('hit' !== $marker->variant) {
                    $cells[] = [
                        'class' => 'grid size-6 place-items-center rounded-sm bg-softblue-50/60 sm:size-8 '.$anim,
                        'token' => self::missMarker('size-2 sm:size-2.5', '' !== $anim),
                    ];
                    continue;
                }

                $isSunk = null !== $ship && isset($sunk[$ship->variant]);
                $cells[] = [
                    'class' => 'grid size-6 place-items-center rounded-sm sm:size-8 '.($isSunk ? 'bg-terracotta-200' : 'bg-white shadow-soft').' '.$anim,
                    'token' => [
                        'outer' => $isSunk ? '#a13f30' : $marker->outerColor,
                        'icon' => 'x',
                        'symbolColor' => '#ffffff',
                        'size' => $isSunk ? 'size-5 sm:size-6' : 'size-4 sm:size-5',
                        'shape' => $isSunk ? 'square' : 'round',
                        'shadow' => false,
                        'class' => '' !== $anim ? 'anim-pop' : '',
                    ],
                ];
            }
        }

        return [
            'cols' => $shots->width,
            'rows' => $shots->height,
            'class' => 'grid gap-0.5 rounded-2xl bg-warmgray-500/50 p-2',
            'cells' => $cells,
            'revealed' => $revealed,
        ];
    }

    /**
     * @return array<string, mixed> token params for the splash left where a shot hit open water
     */
    private static function missMarker(string $size, bool $fresh): array
    {
        return ['outer' => '#9fb4c7', 'size' => $size, 'shadow' => false, 'class' => $fresh ? 'anim-pop' : ''];
    }

    private function opponent(GameState $state, string $playerId): Player
    {
        return $state->players[0]->id === $playerId ? $state->players[1] : $state->players[0];
    }
}
