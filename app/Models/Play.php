<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Number;
use NumberFormatter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * @property int $id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int $game_id
 * @property string $play
 * @property int|null $command
 * @property int|null $plate_appearance
 * @property int|null $inning
 * @property int|null $inning_half
 * @property int $run_scoring
 * @property string|null $human
 * @property string|null $game_event
 * @property-read \App\Models\BallInPlay|null $ballInPlay
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereCommand($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereGameEvent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereGameId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereHuman($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereInning($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereInningHalf($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play wherePlateAppearance($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play wherePlay($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereRunScoring($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Play whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class Play extends Model
{
    use HasFactory;

    protected $fillable = ['play'];

    protected static function booted() {
        static::saved(function (self $play) {
            if ($play->tempBallInPlay) {
                $play->tempBallInPlay->play()->associate($play);
                $play->tempBallInPlay->save();
            }
        });
    }

    const POSITIONS = [
        1 => 'pitcher',
        2 => 'catcher',
        3 => 'first base',
        4 => 'second base',
        5 => 'third base',
        6 => 'shortstop',
        7 => 'left field',
        8 => 'center field',
        9 => 'right field',
    ];

    const TRAJECTORIES = [
        'B' => 'bunt',
        'G' => 'ground ball',
        'L' => 'line drive',
        'F' => 'fly ball',
        'P' => 'pop up',
        'FF' => 'foul fly',
        'PF' => 'pop foul',
    ];

    const OUT_TRAJECTORIES = [
        'B' => 'out on bunt to :fielder',
        'G' => 'grounds out to :fielder',
        'GDP' => 'grounds into double play; :fielder',
        'GTP' => 'grounds into triple play; :fielder',
        'L' => 'lines out to :fielder',
        'F' => 'flies out to :fielder',
        'P' => 'pops out to :fielder',
        'FF' => 'flies out to :fielder in foul territory',
        'PF' => 'pops out to :fielder in foul territory',
        'IF' => 'out on infield fly, out to :fielder',
        'SAF' => 'out on sacrifice fly to :fielder',
        'SAB' => 'out on sacrifice bunt to :fielder',
    ];

    const BASES = [
        '0' => 'first',
        '1' => 'second',
        '2' => 'third',
        '3' => 'home',
    ];

    const HIT = [
        '1' => 'singles',
        '2' => 'doubles',
        '3' => 'triples',
        '4' => 'homers',
    ];

    /** @var ?string */
    private $humanBuffer = null;

    /** @var ?string */
    private $fieldingBuffer = null;

    /** @var ?BallInPlay tempBallInPlay */
    private $tempBallInPlay = null;

    /** @var ?string $lastPitch */
    private $lastPitch = null;

    private $forceOuts = 0;
    public $outsRecorded = [];
    /**
     * @var ?array multiPlay Used to track the state of multi runner plays, where we have more than one forced advance and need to work out the order of events.
     */
    private $multiPlay = null;
    private $forced = [];

    public $actions = [];
    private $currentRunner = null;

    private function addAction($playerId, $base) {
        if (!isset($this->actions[$playerId])) {
            $this->actions[$playerId] = [];
        }
        $this->actions[$playerId][] = $base;
    }

    public function apply(Game $game) {
        $log = new StringConsumer($this->play);
        $this->command = true;
        // Comment
        if ($log->consume('#')) {
            return;
        }

        if (auth()->check() && !$game->scorer) {
            $game->scorer()->associate(auth()->user());
        }

        $this->inning = $game->inning;
        $this->inning_half = $game->half;
        $this->plate_appearance = false;
        $this->outsRecorded = [];

        if ($log->consume('Side Away')) {
            $nf = new NumberFormatter('en_US', NumberFormatter::ORDINAL);
            $this->game_event = 'End of the ' . ($game->half ? '' : 'top of the ') . $nf->format($game->inning) . ' inning.';
            $this->game_event .= " {$game->away_team->short_name} {$game->score[0]} to {$game->home_team->short_name} {$game->score[1]}.";
            $game->sideAway();
            return;
        }

        if ($log->consume('Game Over')) {
            $nf = new NumberFormatter('en_US', NumberFormatter::ORDINAL);
            // Because we might get called at the end of an inning, we need to make sure the game's inning is that of the last play.
            $lastPlay = $game->plays()->whereCommand(false)->orderByDesc('id')->first();
            $game->inning = $lastPlay?->inning ?? $game->inning;
            $game->half = $lastPlay?->inning_half ?? $game->half;

            $overriden = false;
            if ($log->consume(' !')) {
                // Scores is being overriden.
                $matches = [];
                throw_unless(preg_match('/^(\d+)-(\d+)/', (string)$log, $matches), 'Expected score format "Game Over !X-Y"');
                $game->score[0] = intval($matches[1]);
                $game->score[1] = intval($matches[2]);
                $log->consume($matches[0]);
                $overriden = true;
            }

            $this->game_event = 'End of the game. Final score: ';
            $this->game_event .= " {$game->away_team->short_name} {$game->score[0]} to {$game->home_team->short_name} {$game->score[1]}.";
            $game->ended = true;

            // Work out pitchers of record.
            $lead = $game->score[0] - $game->score[1];
            if ($lead && !$overriden) {
                // Ensure the starter went 5 innings for a win.
                $win = $game->pitchersOfRecord['winning'];
                $loss = $game->pitchersOfRecord['losing'];

                if ($game->pitchers[$lead > 0 ? 0 : 1][0]->is($win) && ($win->stats['TO'] ?? 0) < 15) {
                    $win = null;
                    if ($log->consume(' #')) {
                        $win = $game->pitchers[$lead > 0 ? 0 : 1][$log->upto(' ') - 1];
                        $game->pitchersOfRecord['winning'] = $win;
                    }
                }

                $save = $game->pitchersOfRecord['saving'];
                if (!$save) {
                    // Check if the last pitcher qualifies for a save.
                    $lastPitcher = end($game->pitchers[$lead > 0 ? 0 : 1]);
                    if ($lastPitcher && ($lastPitcher->stats['TO'] ?? 0) >= 9) {
                        $save = $lastPitcher;
                        $game->pitchersOfRecord['saving'] = $save;
                    }
                }
                if ($save && $save->is($win)) {
                    $save = null;
                    $game->pitchersOfRecord['saving'] = null;
                }

                throw_unless($loss, 'Losing pitcher not set');
                $loss->evt('Loss');
                if ($win) {
                    $win->evt('Win');
                    $game->pitchersOfRecord['winning'] = $win;
                    $this->game_event .= "\nWinning pitcher: {$win?->person?->fullName()}";
                }
                if ($loss) {
                    $this->game_event .= " Losing pitcher: {$loss->person->fullName()}";
                }
                if ($save) {
                    $save->evt('Save');
                    $game->pitchersOfRecord['saving'] = $save;
                    $this->game_event .= " Save: {$save->person->fullName()}";
                }
            } else {
                $game->pitchersOfRecord = [
                    'winning' => null,
                    'losing' => null,
                    'saving' => null,
                ];
            }

            return;
        }

        if ($log->consume('$')) {
            // Key value pair for game state override, in format $ ?key=value
            $matches = [];
            throw_unless(preg_match('/^([^=]+)=(.+)/', (string)$log, $matches), 'Expected key value format "$key=value"');
            [$k, $v] = [trim($matches[1]), trim($matches[2])];
            if ($v === 'NOW') {
                $v = Carbon::now()->timezone($game->timeZone)->toDateTimeString();
                $this->play = "\$$k=$v";
            }
            $metadata = $game->metadata ?? [];
            $metadata[$k] = $v;
            $game->metadata = $metadata;
            return;
        }

        // Lineups
        if ($log->consume('@')) {
            $matches = [];
            preg_match('/^([^ ]+) +([^,]+), ([a-zA-Z][a-zA-Z -]*[a-zA-Z]) *(?:#(\d+))?(?:: (.*))?$/', $log, $matches);
            $team = $game->home_team->short_name === $matches[1] ? $game->home_team : $game->away_team;
            $person = Person::where('firstName', $matches[3])->where('lastName', $matches[2])->first();
            if (!$person) {
                $person = new Person(['firstName' => $matches[3], 'lastName' => $matches[2]]);
                $person->save();
            }
            $player = $game->players->first(fn($p) => $p->person_id === $person->id && $p->team_id === $team->id);
            if (!$player) {
                $player = new Player();
                $player->person()->associate($person);
                $player->team()->associate($team);
                $player->game()->associate($game);
                $player->push();
            } else {
                // Reset stats for re-entry.
                $player->stats = [];
            }
            $player->evt('G');
            $player->evt('GS');
            if (isset($matches[4])) {
                $player->number = $matches[4];
            }
            $game->substitute($game->home_team()->is($team), $player, null, $matches[5]);
            // If the game has started, we need to log the lineup addition.
            if ($game->inning > 1 || $game->half > 0 || $game->outs || $game->balls || $game->strikes || $game->score[0] || $game->runners) {
                $this->log("{$person->lastName} enters the game for {$team->name} playing " . (Play::POSITIONS[$matches[5]] ?? 'EH') . ".");
            }
            return;
        }

        // Pinch Hitter
        if ($log->consume('PH @')) {
            $player = $this->insertPlayer($game, $log);
            $this->log($player->person->lastName . " pinch hits for {$game->hitting()->person->lastName}");
            $game->substitute($game->half, $player, $game->hitting(), 'PH');
            return;
        }

        // Pinch Runner
        if ($log->consume('PR')) {
            $replacing = match (true) {
                boolval($log->consume('1')) => $game->bases[0],
                boolval($log->consume('2')) => $game->bases[1],
                boolval($log->consume('3')) => $game->bases[2],
            };
            $log->consume(' @');
            $player = $this->insertPlayer($game, $log);
            $this->log($player->person->lastName . " pinch runs for {$replacing->person->lastName}");
            $game->substitute($game->half, $player, $replacing, 'PR');
            return;
        }

        // Defensive Substitution
        if ($log->consume('DSUB @')) {
            $home = ($game->half+1)%2;
            $position = 'EH';
            $lineupSpot = null;
            $player = $this->insertPlayer($game, $log, $position, $lineupSpot);
            if ($lineupSpot === null) {
                $replacing = $game->defense[$home][$position];
            } else {
                // Replace the player in the lineup spot.
                $replacing = end($game->lineup[$home][$lineupSpot - 1]);
            }
            $this->log($player->person->lastName . " replaces {$replacing->person->lastName} playing " . (Play::POSITIONS[$position] ?? $position) . ".");
            $game->substitute($home, $player, $replacing, $position);
            return;
        }

        // Skip Hitter
        if ($log->consume('-')) {
            $game->batterUp();
            return;
        }

        // Defensive swap
        if ($log->consume('DC #')) {
            $player = end($game->lineup[($game->half+1)%2][$log->upto(' -> ') - 1]);
            throw_unless($log->consume(' -> '), 'Expected " -> "');
            $position = (string)$log;
            foreach ($game->defense[($game->half+1)%2] as $pos => $p) {
                if ($p->is($player)) {
                    unset($game->defense[($game->half+1)%2][$pos]);
                    break;
                }
            }
            $game->defense[($game->half+1)%2][$position] = $player;
            $this->log($player->person->lastName . " moves to " . (Play::POSITIONS[$position] ?? $position));
            if ($position === '1') {
                $game->pitcherChange(($game->half+1)%2, $player);
            }
            return;
        }

        // Manfred Runner
        if ($log->consume('MF #')) {
            $player = end($game->lineup[($game->half)%2][$log->upto(' -> ') - 1]);
            throw_unless($log->consume(' -> '), 'Expected " -> "');
            $base = (string)$log;
            $game->bases[$base - 1] = $player;
            $game->advanceRunner($player, $base, false, false, 'MF');
            $this->log("Extra runner {$player->person->lastName} placed at " . Number::ordinal($base) . ".");
            $this->logA(" {$game->away_team->short_name} {$game->score[0]} to {$game->home_team->short_name} {$game->score[1]}.");
            return;
        }

        // Override Count
        if ($log->consume('SC ')) {
            $count = [];
            throw_unless(preg_match('<^(\d)-(\d)$>', (string)$log, $count), 'Expected count format "X-Y"');
            $game->balls = intval($count[1]);
            $game->strikes = intval($count[2]);
            $this->log("Count set to {$log}.");
            return;
        }

        // Human Readable Alert
        if ($log->consume('!')) {
            $this->log(trim((string)$log));
            return;
        }

        $this->command = false;

        if ($log->consume('blk')) {
            $game->pitching()->evt('BLK');
            // For each runner, advance one base.
            foreach (array_reverse($game->bases, true) as $k => $p) {
                if ($p) {
                    $this->logBuffer($game->bases[$k]->person->lastName);
                    $game->advanceRunner($p, 1, true);
                    $this->advance($game, $k, $k+1);
                    $this->log($this->humanBuffer . ".");
                }
            }
            if ($log->consume('!')) {
                // In some junior contexts, the balk counts as a pitch for pitch count, but by rule it does not.
                $game->pitching()->evt('Pitch');
            }
            $this->log("{$game->pitching()->person->lastName} balks.");
            return;
        }

        while (!$log->empty()) {
            if ($log->consume('.') ?:
                $log->consume('b') ?:
                $log->consume('i') ?:
                $log->consume('p')) {  // Ball
                $game->balls = min($game->balls + 1, 3);
                $game->pitching()->evt('Balls');
                $game->hitting()->evt('hBalls');
                $this->lastPitch = '.';
            } else if ($p = ($log->consume('c') ?:  // Called Strike
                             $log->consume('s') ?:  // Swinging Strike
                             $log->consume('e') ?:  // Dropped foul ball
                             $log->consume('f') ?:  // Foul
                             $log->consume('r') ?:  // Foul (runner going)
                             $log->consume('g') ?:  // Foul (bunt)
                             $log->consume('x') ?:  // In Play
                             $log->consume('t'))) {
                $this->lastPitch = $p;
                if (($game->balls == 0) && ($game->strikes == 0)) {
                    $game->pitching()->evt('FPS');
                }
                $game->strikes = min($game->strikes + 1, 2);
                $game->pitching()->evt('Strikes');
                $game->hitting()->evt('hStrikes');
            } else if ($log->consume(',')) {
                // We're into the play section.
                $actions = preg_split('/,/', $log);
                $br = array_shift($actions);
                $this->forced[] = boolval($br);
                foreach ($actions as $i => $action) {
                    $this->forced[] = $this->forced[$i] && $action;
                }
                if (count($actions) > 3) {
                    $ballLocation = array_pop($actions);
                }
                // if (count($actions) > 3) {
                //     $this->handlePitchedBall(array_pop($actions));
                // }

                // Handle base runners.
                foreach (array_reverse($actions, true) as $b => $action) {
                    $this->currentRunner = $b + 1;
                    if (!$action) continue;
                    $this->logBuffer($game->bases[$b]->person->lastName);
                    foreach (preg_split('/\//', $action) as $i => $event) {
                        $sb = $b;
                        if ($i) {
                            $this->logBuffer(",");
                            $sb = $b + 1;
                        }
                        $b = $this->handleBaseEvent($game, $b, $event);
                        // Only the first event will force.
                        $this->forced[$sb] = false;
                    }
                    $this->log($this->humanBuffer . ".");
                }
                if ($br) {
                    $this->plate_appearance = true;
                    $this->currentRunner = 0;
                    $this->logBuffer($game->hitting()->person->lastName);
                    $b = -1;
                    foreach (preg_split('/\//', $br) as $event) {
                        $event = new StringConsumer($event);
                        if ($b > -1) {
                            $this->logBuffer(",");
                            $b = $this->handleBaseEvent($game, $b, $event);
                        } elseif ($event->consume('K')) {
                            $game->hitting()->evt('AB');
                            $game->hitting()->evt('SO');
                            $game->pitching()->evt('K');
                            $game->hitting()->evt($this->lastPitch === 'c' ? 'SOC' : 'SOS');
                            $game->pitching()->evt($this->lastPitch === 'c' ? 'KC' : 'KS');
                            $tb = self::getBases($event);
                            $this->logBuffer(match ($this->lastPitch) {
                                'c' => "strikes out looking",
                                's' => "strikes out swinging",
                                't' => "strikes out on a foul tip",
                                default => "strikes out"
                            });
                            if ($event == 'WP') {
                                $game->pitching()->evt('WP');
                                $b = $this->advance($game, -1, $tb - 1, "and reaches :base on wild pitch");
                                $game->advanceRunner($game->hitting(), $tb, true, false, 'E');
                            } elseif ($event == 'PB') {
                                $game->fielding(2)->evt('PB');
                                $b = $this->advance($game, -1, $tb - 1, "and reaches :base on passed ball");
                                $game->advanceRunner($game->hitting(), $tb, false, true, 'E');
                            } elseif ($event == 'BTS') {
                                $this->addAction($game->hitting()->id, -1);
                                $game->fielding(2)->evt('PO');
                                $game->fielding(2)->evt('PO.2');
                                $game->out();
                                $this->outsRecorded[] = [0 => 2];
                                $this->logBuffer("on bunted third strike");
                            } elseif ($event == '2') {
                                $this->addAction($game->hitting()->id, -1);
                                $game->fielding(2)->evt('PO');
                                $game->fielding(2)->evt('PO.2');
                                $game->out();
                                $this->outsRecorded[] = [0 => 2];
                            } else {
                                if ($this->handleFielding($game, $event)) {
                                    $b = $this->advance($game, -1, $tb - 1, "reaches :base on {$this->fieldingBuffer}");
                                    $game->advanceRunner($game->hitting(), $tb, false, true, 'E');
                                }
                            }
                        } elseif ($event->consume('BB')) {
                            $game->hitting()->evt('BBs');
                            $game->pitching()->evt('BB');
                            $this->logBuffer("walks");
                            $b = $this->advance($game, -1, 0, false);
                            $game->advanceRunner($game->hitting(), 1, true, false, 'W');
                        } elseif ($event->consume('IBB')) {
                            $game->hitting()->evt('BBs');
                            $game->hitting()->evt('IBBs');
                            $game->pitching()->evt('BB');
                            $game->pitching()->evt('IBB');
                            $this->logBuffer("walked intentionally");
                            $b = $this->advance($game, -1, 0, false);
                            $game->advanceRunner($game->hitting(), 1, true, false, 'W');
                        } elseif ($event->consume('HBP')) {
                            $game->hitting()->evt('HPB');
                            $game->pitching()->evt('HBP');
                            $b = $this->advance($game, -1, 0, false);
                            $game->advanceRunner($game->hitting(), 1, true, false, 'HP');
                            $this->logBuffer("hit by pitch");
                        } elseif ($event->consume('CI')) {
                            $game->hitting()->evt('CI');
                            $game->fielding('2')->evt('E');
                            $game->pitching()->evt('ABOE');
                            $b = $this->advance($game, -1, 0, "reaches :base on catcher's interference");
                            $game->advanceRunner($game->hitting(), 1, false, true, 'E');
                        } elseif (($sac = $event->consume('SAF')) ||
                                  ($sac = $event->consume('SAB'))) {
                            $tb = self::getBases($event);
                            $game->hitting()->evt($sac);
                            $game->pitching()->evt("{$sac}A");
                            $hit = true;
                            if ($this->handleFielding($game, $event, $hit)) {
                                $b = $this->advance($game, -1, $tb - 1,  __("reaches :base on sacrifce {$this->fieldingBuffer}", [
                                    'type' => $tb < 4 ? self::HIT[$tb] : 'scores',
                                    'base' => self::BASES[$tb - 1],
                                ]));
                                $game->advanceRunner($game->hitting(), $tb, $hit, !$hit);
                            } else {
                                $this->logBuffer(__(self::OUT_TRAJECTORIES[$sac], ["fielder" => $this->fieldingBuffer]));
                            }
                            $this->handleBattedBall($game, $sac, BallInPlayResult::OUT, $ballLocation ?? null);
                        } elseif (($bb = $event->consume('B')) ||
                                  ($bb = $event->consume('G')) ||
                                  ($bb = $event->consume('FF')) ||
                                  ($bb = $event->consume('F')) ||
                                  ($bb = $event->consume('IF')) ||
                                  ($bb = $event->consume('L')) ||
                                  ($bb = $event->consume('PF')) ||
                                  ($bb = $event->consume('P'))) {
                            $game->hitting()->evt('AB');
                            $game->hitting()->evt("BIP$bb");
                            $hit = true;
                            // reaches on an error by the fielder
                            // grounds out to the fielder.
                            $tb = self::getBases($event);
                            $decisiveError = false;
                            if ($this->handleFielding($game, $event, $hit)) {
                                $decisiveError = !$hit && !str_starts_with($event, 'FC');
                                if (in_array($bb, ['FF', 'PF']) && $decisiveError) {
                                    // Muffed foul flies are treated as errors but don't advance the runner, so we need to reset the error here.
                                    $this->plate_appearance = false;
                                    $tb = 0;
                                }
                                $game->advanceRunner($game->hitting(), $tb, $hit, $decisiveError, $hit ? 'H' : 'E');
                                $format = null;
                                if ($hit) {
                                    $game->hitting()->evt("$tb");
                                    $game->pitching()->evt('HA');
                                    $tb === 4 && $game->pitching()->evt('HRA');
                                    $format = __(":type on a :trajectory", [
                                        'type' => self::HIT[$tb],
                                        'trajectory' => self::TRAJECTORIES[$bb],
                                    ]);
                                } else if ($tb) {
                                    $format = __("reaches :base on {$this->fieldingBuffer}", [
                                        'type' => $tb < 4 ? self::HIT[$tb] : 'scores',
                                        'base' => self::BASES[$tb - 1],
                                    ]);
                                    $game->pitching()->evt('ABOE');
                                } else {
                                    $this->log(__('Muffed catch :fielder.', ['fielder' => $this->fieldingBuffer]));
                                    return;
                                }
                                if ($tb < 4) {
                                    $b = $this->advance($game, -1, $tb - 1, $format);
                                } else {
                                    $this->addAction($game->hitting()->id, 3);
                                    $game->scores();
                                    $this->run_scoring = true;
                                    $game->hitting()->evt('R');
                                    $hit && $game->hitting()->evt('RBI');
                                    $this->logBuffer($format);
                                }
                            } else {
                                if ($tb > 0) $this->addAction($game->hitting()->id, 0);
                                $this->addAction($game->hitting()->id, -1);
                                $game->pitching()->evt($bb == 'G' ? 'GO' : 'AO');
                                if ($bb == 'G' && $this->forceOuts) {
                                    $bb = $this->forceOuts == 2 ? 'GTP' : 'GDP';
                                    $this->forceOuts = 2;
                                } else {
                                    $this->forceOuts = 0;
                                }
                                $this->logBuffer(__(self::OUT_TRAJECTORIES[$bb], ["fielder" => $this->fieldingBuffer]));
                            }
                            $bbResult = match (true) {
                                $hit && $tb == 4 => BallInPlayResult::HOME_RUN,
                                $hit && $tb == 3 => BallInPlayResult::TRIPLE,
                                $hit && $tb == 2 => BallInPlayResult::DOUBLE,
                                $hit && $tb == 1 => BallInPlayResult::SINGLE,
                                $decisiveError => BallInPlayResult::ERROR,
                                default => BallInPlayResult::OUT,
                            };
                            $this->handleBattedBall($game, $bb, $bbResult, $ballLocation ?? null);
                        } elseif ($event->consume('MFF')) {
                            // Muffed foul fly, error, At Bat continues.
                            // Need to handle batter being an expected out.
                            $this->handleFielding($game, "E{$event}");
                            $this->plate_appearance = false;
                            $this->log("With {$game->hitting()->person->lastName} batting, {$this->fieldingBuffer} on foul fly.");
                            $game->advanceRunner($game->hitting(), 0, false, true);
                            return;
                        } else {
                            $game->hitting()->evt('AB');
                            $b = $this->handleBaseEvent($game, $b, $event);
                        }
                    }
                    if ($this->forceOuts >= 2) {
                        $game->hitting()->evt('GDP');
                    }
                    $this->log($this->humanBuffer . ".");
                    $game->hitting()->evt('PA');
                    $game->pitching()->evt('BFP');
                    $game->batterUp();
                } else {
                    $this->log("With {$game->hitting()->person->lastName} batting, ");
                }
                if (\count($this->outsRecorded) > 1) {
                    // Give fielders credit for participating in a double play or triple play.
                    // We need to work out whether their was a misplay in between outs or whether we have clean chain.
                    $longestChain = $this->longestChain($this->outsRecorded);
                    if (\count($longestChain) > 1) {
                        $play = \count($longestChain) == 2 ? 'DP' : 'TP';
                        collect($longestChain)->flatten()->unique()
                            ->each(fn($pos) => $game->fielding($pos)->evt($play))
                            ->each(fn($pos) => $game->fielding($pos)->evt("$play.$pos"));
                    }
                }
                $this->logA(trans_choice(":outs out.|:outs out.", $game->outs, ['outs' => $game->outs]));
                if ($game->outs >= 3) {
                    $nf = new NumberFormatter('en_US', NumberFormatter::ORDINAL);
                    $this->game_event = 'End of the ' . ($game->half ? '' : 'top of the ') . $nf->format($game->inning) . ' inning.';
                    $this->game_event .= " {$game->away_team->name} {$game->score[0]} to {$game->home_team->name} {$game->score[1]}.";
                    $game->sideAway();
                }
                return;
            }
        }
    }

    public function longestChain(array $chains, $holder = null): array {
        if (empty($chains)) {
            return [];
        }
        $longest = [];
        foreach ($chains as $i => $chain) {
            if ($holder && $chain[0] !== $holder) {
                continue;
            }
            $arg = array_filter($chains, fn($_, $j) => $j !== $i, ARRAY_FILTER_USE_BOTH);
            $result = $this->longestChain($arg, end($chain));
            if (count($result) + 1 > count($longest)) {
                $longest[$i] = $chain;
                foreach ($result as $r => $c) {
                    $longest[$r] = $c;
                }
            }
        }
        return $longest;
    }

    public static function getBases(StringConsumer $event): int {
        switch (true) {
            case $event->consume('`'):
                return -4;
            case $event->consume('$'):
                return 4;
            case $event->consume('#'):
                return 3;
            case $event->consume('@'):
                return 2;
            case $event->consume('!'):
            default:
                return 1;
        }
    }

    public function handleBaseEvent(Game $game, int $b, $event) {
        $matches = [];
        $countStats = true;
        $hit = true;
        $runner = $b > -1 ? $game->bases[$b] : $game->hitting();
        if (preg_match('/^\((.*)\)$/', $event, $matches)) {
            $event = $matches[1];
            $countStats = false;
        }
        $event = new StringConsumer($event);

        if ($event->consume('ER')) {
            $game->runners[$runner->id]['earned'] = 4;
            // $game->runners[$runner->id]['pitcher']->evt('ER');
        } elseif ($event->consume('UR')) {
            $stats = $game->runners[$runner->id]['pitcher']->stats;
            $stats['ER'] = ($stats['ER'] ?? 0) - 1;
            $game->runners[$runner->id]['pitcher']->stats = $stats;
        }

        $logFormat = null;

        $bases = self::getBases($event);
        $stat = null;
        if (($stat = $event->consume('SB')) ||
            ($stat = $event->consume('Sb')) ||
            ($stat = $event->consume('DSB')) ||
            ($stat = $event->consume('DSb'))
        ) {
            $countStats && throw_unless($game->fielding(1), "no-one at catcher.")->evt('PSB');
            $countStats && throw_unless($game->fielding(2), "no-one at catcher.")->evt('CSB');
            $game->advanceRunner($runner, $bases);
            $logFormat = "steals :base";
        } elseif ($event->consume('CS')) {
            $countStats && throw_unless($game->fielding(1), "no-one at catcher.")->evt('PCS');
            $countStats && throw_unless($game->fielding(2), "no-one at catcher.")->evt('CCS');
            $runner->evt('CS');
            if (!$this->handleFielding($game, $event, $hit, $countStats)) {
                $targetBase = $b + 1;
                $this->addAction($runner->id, $targetBase);
                $bases = -10000000000;
                $game->advanceRunner($runner, $bases);
                $this->logBuffer(__("caught stealing :base by :fielding", [
                    'base' => self::BASES[$targetBase],
                    'fielding' => $this->fieldingBuffer,
                ]));
            } else {
                if ($bases < 0) {
                    $bases = 0;
                    $this->logBuffer(" caught stealing, {$this->fieldingBuffer}");
                } else {
                    $logFormat = '[0,2] caught stealing, reaches :base on ' . $this->fieldingBuffer . '|[3,*] picked off, scores on ' . $this->fieldingBuffer;
                }
                $game->advanceRunner($runner, $bases, false, true);
            }
        } elseif ($event->consume('PB')) {
            $countStats && $game->fielding(2)->evt('PB');
            $game->advanceRunner($runner, $bases, false);
            $logFormat = '[0,2] to :base on a passed ball|[3,*] scores on a passed ball';
        } elseif ($event->consume('WP')) {
            $countStats && $game->pitching()->evt('WP');
            $game->advanceRunner($runner, $bases, true);
            $logFormat = '[0,2] to :base on a wild pitch|[3,*] scores on a wild pitch';
        } elseif ($event->consume('DI')) {
            $game->advanceRunner($runner, $bases);
            $logFormat = '[0,2] to :base on defensive indifference|[3,*] scores on defensive indifference';
        } elseif ($event->empty() && ($b + $bases > 2)) {
            // NOTE: for GIDP or ROE 2 outs need to use FC.
            $countStats && $game->hitting()->evt('RBI');
            $game->advanceRunner($runner, $bases);
        } elseif ($event->consume('POCS')) {
            $countStats && str_starts_with($event, '1') && $game->pitching()->evt('POs');
            $countStats && throw_unless($game->fielding(1), "no-one at catcher.")->evt('PCS');
            $countStats && throw_unless($game->fielding(2), "no-one at catcher.")->evt('CCS');
            $runner->evt('CS');
            $text = 'picked off and caught stealing';
            if (!$this->handleFielding($game, $event, $hit, $countStats)) {
                $targetBase = $b + 1;
                $this->addAction($runner->id, $targetBase);
                $bases = -10000000000;
                $game->advanceRunner($runner, $bases);
                $this->logBuffer(__("{$text} :base by :fielding", [
                    'base' => self::BASES[$targetBase],
                    'fielding' => $this->fieldingBuffer,
                ]));
            } else {
                if ($bases < 0) {
                    $bases = 0;
                    $this->logBuffer(" {$text}, {$this->fieldingBuffer}");
                } else {
                    $logFormat = "[0,2] {$text}, reaches :base on {$this->fieldingBuffer}|[3,*] picked off, scores on {$this->fieldingBuffer}";
                }
                $game->advanceRunner($runner, $bases, false, true);
            }
        } elseif ($event->consume('PO')) {
            $countStats && str_starts_with($event, '1') && $game->pitching()->evt('POs');
            if (!$this->handleFielding($game, $event, $hit, $countStats)) {
                $targetBase = $b;
                $this->addAction($runner->id, $targetBase);
                $bases = -10000000000;
                $game->advanceRunner($runner, $bases);
                $this->logBuffer(__("picked off at :base by :fielding", [
                    'base' => self::BASES[$targetBase],
                    'fielding' => $this->fieldingBuffer,
                ]));
            } else {
                if ($bases < 0) {
                    $bases = 0;
                    $this->logBuffer(" picked off, {$this->fieldingBuffer}");
                }
                $game->advanceRunner($runner, $bases, false, true);
                $logFormat = '[0,2] picked off, reaches :base on ' . $this->fieldingBuffer . '|[3,*] picked off, scores on ' . $this->fieldingBuffer;
            }
        } elseif (($rule = $event->consume('MB') ?:
                    $event->consume('PPR') ?:
                    $event->consume('ROL') ?:
                    $event->consume('INT') ?:
                    $event->consume('RRO') ?:
                    $event->consume('HBB') ?:
                    $event->consume('UA'))) {
            $this->handleFielding($game, $event, $hit, $countStats);
            $targetBase = gmp_strval(gmp_mod($b+$bases, 4));
            $this->addAction($runner->id, (int)$targetBase);
            $logFormat = match($rule) {
                'MB' => 'missed :base, putout by :fielding',
                'PPR' => 'passed runner, putout by :fielding',
                'ROL' => 'out of the baseline when advancing to :base, putout by :fielding',
                'INT' => 'out on interference when advancing to :base, putout by :fielding',
                'RRO' => 'out running the bases in reverse order to :base, putout by :fielding',
                'HBB' => 'hit by a batted ball, putout by :fielding',
                false => 'out at :base, :fielding',
                default => 'putout at :base unusually, :fielding',
            };

            $this->logBuffer(__($logFormat, [
                'base' => self::BASES[$targetBase],
                'fielding' => $this->fieldingBuffer,
            ]));
            $bases = -10000000000;
            $game->advanceRunner($runner, $bases);
        } elseif ($event->consume('FC')) {
            $logFormat = '[0,2] to :base on throw|[3,*] scores on throw';
            $game->advanceRunner($runner, $bases);
        } else {
            $descisive = str_contains($event, 'WT') || str_contains($event, 'E');
            if ($this->handleFielding($game, $event, $hit, $countStats)) {
                $bases = max($bases, 0);
                $game->advanceRunner($runner, $bases, $hit, $descisive);
                if ($this->fieldingBuffer !== null) {
                    $logFormat = $bases ? '[0,2] to :base on ' . $this->fieldingBuffer . '|[3,*] scores on ' . $this->fieldingBuffer : '[*]stays at :base on ' . $this->fieldingBuffer;
                }
            } else {
                $this->forceOuts += $this->forced[$b] ?? 0 ? 1 : 0;
                $targetBase = $bases < 1 ? $b : $b + 1;
                $this->addAction($runner->id, $targetBase);
                $bases = -10000000000;
                $game->advanceRunner($runner, $bases);
                $this->logBuffer(__("put out at :base by :fielding", [
                    'base' => self::BASES[$targetBase],
                    'fielding' => $this->fieldingBuffer,
                ]));
            }
        }
        if ($stat) $countStats && $game->bases[$b]->evt($stat);
        $this->advance($game, $b, $b + $bases, $logFormat);
        return $b + $bases;
    }

    /**
     * @return bool true if no out was made.
     */
    public function handleFielding(Game $game, StringConsumer|string $event, bool &$hit = true, bool $countStats = true): bool {
        $this->fieldingBuffer = null;
        if (!((string)$event)) return true;
        if (str_starts_with($event, 'FC')) {
            $this->fieldingBuffer = 'fielder\'s choice';
            $hit = false;
            return true;
        }
        $handled = [];
        $handlers = preg_split('/-/', $event);
        $chain = array_map('intval', array_filter($handlers, 'intval'));
        foreach ($handlers as $k => $pos) {
            $pos = new StringConsumer($pos);
            if ($type = ($pos->consume('WT') || $pos->consume('E'))) {
                // Decisive, remove the runner.
                $countStats && throw_unless($game->fielding($pos))->evt('E');
                $countStats && $game->fielding($pos)->evt("E.$pos");
                $this->fieldingBuffer = ($type == 'E' ? 'fielding ' : 'throwing ') . 'error by ' . self::POSITIONS[(string)$pos] . ' ' . $game->fielding($pos)->person->lastName;
                $hit = false;
                return true;
            } elseif ($type = ($pos->consume('wt') || $pos->consume('e'))) {
                $countStats && throw_unless($game->fielding($pos))->evt('E');
                $countStats && $game->fielding($pos)->evt("E.$pos");
                $this->fieldingBuffer = ($type == 'e' ? 'fielding ' : 'throwing ') . 'error by ' . self::POSITIONS[(string)$pos] . ' ' . $game->fielding($pos)->person->lastName;
                $hit = false;
                return true;
            } elseif ($k < count($handlers) - 1 && !array_key_exists((string)$pos, $handled)) {
                $countStats && throw_unless($game->fielding($pos))->evt('A');
                $countStats && $game->fielding($pos)->evt("A.$pos");
                $this->fieldingBuffer .= self::POSITIONS[(string)$pos] . ' ' . $game->fielding($pos)->person->lastName . ' to ';
                $handled[(string)$pos] = true;
            } elseif ($k == count($handlers) - 1) {
                $countStats && throw_unless($game->fielding($pos))->evt('PO');
                $countStats && $game->fielding($pos)->evt("PO.$pos");
                $game->out();
                $hit = false;
                $this->outsRecorded[$this->currentRunner] = $chain;
                $this->fieldingBuffer .= self::POSITIONS[(string)$pos] . ' ' . $game->fielding($pos)->person->lastName;
                return false;
            }
        }
        return true;
    }

    private function insertPlayer(Game $game, StringConsumer $log, string &$position = '', ?string &$lineupSpot = null): Player {
        $matches = [];
        // Expected log format (optional parts in brackets):
        //   "<TEAM> <LAST>, <FIRST> [#<NUMBER>] [: <POSITION>] [ -> #<LINEUP_SPOT>]"
        //
        // Capture groups:
        //  1. ([^ ]+)                - Team short name (non-space sequence).
        //  2. ([^,]+)                - Last name, up to the comma.
        //  3. ([a-zA-Z][a-zA-Z -]*[a-zA-Z])
        //                             - First name (letters, spaces, or hyphens, starting and ending with a letter).
        //  4. (?:#(\d+))?            - Optional uniform number after '#'.
        //  5. (?:: ([^ ]*))?         - Optional position token after ': ' (no spaces).
        //  6. (?: -> #([^ ]*))?      - Optional new lineup spot, introduced by " -> #".
        preg_match('/^([^ ]+) +([^,]+), ([a-zA-Z][a-zA-Z -]*[a-zA-Z]) *(?:#(\d+))?(?:: ([^ ]*))?(?: -> #([^ ]*))?$/', $log, $matches);
        $team = $game->home_team->short_name === $matches[1] ? $game->home_team : $game->away_team;
        $person = Person::where('firstName', $matches[3])->where('lastName', $matches[2])->first();
        if (!$person) {
            $person = new Person(['firstName' => $matches[3], 'lastName' => $matches[2]]);
            $person->save();
        }
        $player = $game->players->first(fn($p) => $p->person->is($person) && $p->team->is($team));
        if (!$player) {
            $player = new Player();
            $player->team()->associate($team);
            $player->game()->associate($game);
            $player->person()->associate($person);
            $player->push();
            $game->players->push($player);
        }
        // throw_unless(is_array($player->stats), "Player stats must be an array, got " . gettype($player->stats));
        $player->stats = [...($player->stats ?? []), 'G' => 1];
        if (isset($matches[4])) {
            $player->number = $matches[4];
        }
        $player->push();
        if (isset($matches[5])) {
            $position = $matches[5];
        }
        if (isset($matches[6])) {
            $lineupSpot = $matches[6];
        }

        return $player;
    }

    public function advance(Game $game, int $from, int $to, ?string $logFormat = null) {
        if ($from == $to) {
            $logFormat && $this->logBuffer(trans_choice($logFormat, $to, ["base" => $to < 3 ? self::BASES[$to] : 'home']));
            return $to;
        }
        throw_unless($to > 2 || $to < 0 || $game->bases[$to] === null, "Cannot advance to occupied base");
        throw_unless($from < 0 || $game->bases[$from] !== null, "No runner on base to advance");
        $player = $from >= 0 ? $game->bases[$from] : $game->hitting();
        if (is_null($logFormat)) {
            $logFormat = "[0,2] to :base|[3,*] scores";
        }
        if ($to < 0) {
            $this->addAction($player->id, -1);
        }
        elseif ($to < 3) {
            $this->addAction($player->id, $to);
            $game->bases[$to] = $game->bases[$from] ?? $game->hitting();
            if ($logFormat) $this->logBuffer(trans_choice($logFormat, $to, ["base" => self::BASES[$to]]));
        } else {
            $this->addAction($player->id, 3);
            $game->bases[$from]->evt('R');
            $game->scores();
            $this->run_scoring = true;
            if ($logFormat) $this->logBuffer(trans_choice($logFormat, $to, ["base" => 'home']));
        }
        if ($from >= 0) $game->bases[$from] = null;
        return $to;
    }

    private function calculateBattedBallDistance(Game $game, array $position): float {
        // Accepts $game as optional second argument for dimensions/settings
        $args = func_get_args();

        // Get field dimensions from $game->dimensions or fallback
        $dimensions = $game->dimensions ?? [];
        $lf = $dimensions['lf'] ?? 300;
        $cf = $dimensions['cf'] ?? 400;
        $rf = $dimensions['rf'] ?? 300;

        // Get basepath distance from season settings or fallback
        $basepath = $game->home_team->season->scoring_rules['basePath'] ?? 90;
        $diamond_hypot = sqrt(2 * pow($basepath, 2)); // 127.279 for 90ft

        // Calibration table (angles in degrees)
        $calibration = [
            45 => [
                [ 'd' => 173.2411614, 'fd' => $basepath ], // 3B/1B line
                [ 'd' => 319.6122651, 'fd' => $lf ] // LF/3B corner
            ],
            90 => [
                [ 'd' => 0, 'fd' => 0 ],
                [ 'd' => 245, 'fd' => $diamond_hypot ], // 2B
                [ 'd' => 405, 'fd' => $cf ] // CF (405 is default SVG max)
            ],
            135 => [
                [ 'd' => 173.2411614, 'fd' => $basepath ], // 1B/3B line
                [ 'd' => 319.6122651, 'fd' => $rf ] // RF/1B corner
            ],
        ];

        // Infield polygon (same as JS)
        $infield_polygon = [
            [224,160],
            [591,527],
            [-143,527],
        ];
        $svg_distance = sqrt((224 - $position[0]) ** 2 + (405 - $position[1]) ** 2);
        $infield_scale = $diamond_hypot / 245;
        if ($this->isPointInPolygon($position, $infield_polygon)) {
            return $svg_distance * $infield_scale;
        }

        // Calculate angle from home plate (same as JS)
        $dx = $position[0] - 224;
        $dy = 405 - $position[1];
        $angle = fmod((atan2($dy, $dx) * (180 / M_PI) + 360), 360);

        // Find the two closest calibration angles
        $calibrationAngles = array_keys($calibration);
        sort($calibrationAngles);
        $lowerAngle = $calibrationAngles[0];
        $upperAngle = $calibrationAngles[count($calibrationAngles) - 1];
        for ($i = 0; $i < count($calibrationAngles) - 1; $i++) {
            if ($angle >= $calibrationAngles[$i] && $angle <= $calibrationAngles[$i + 1]) {
                $lowerAngle = $calibrationAngles[$i];
                $upperAngle = $calibrationAngles[$i + 1];
                break;
            }
        }

        // Helper: interpolate scale for a given angle's calibration array
        $interpScale = function($calibArr, $svg_distance) {
            $lower = $calibArr[0];
            $upper = $calibArr[count($calibArr) - 1];
            for ($i = 0; $i < count($calibArr) - 1; $i++) {
                if ($svg_distance >= $calibArr[$i]['d'] && $svg_distance <= $calibArr[$i + 1]['d']) {
                    $lower = $calibArr[$i];
                    $upper = $calibArr[$i + 1];
                    break;
                }
            }
            if ($upper['d'] == $lower['d']) return $lower['fd'] / $lower['d'];
            $scale = ($svg_distance - $lower['d']) / ($upper['d'] - $lower['d']);
            $fieldDist = $lower['fd'] + $scale * ($upper['fd'] - $lower['fd']);
            return $fieldDist / $svg_distance;
        };

        $scaleLower = $interpScale($calibration[$lowerAngle], $svg_distance);
        $scaleUpper = $interpScale($calibration[$upperAngle], $svg_distance);
        $angleScale = $scaleLower;
        if ($upperAngle != $lowerAngle) {
            $angleFrac = ($angle - $lowerAngle) / ($upperAngle - $lowerAngle);
            $angleScale = $scaleLower + $angleFrac * ($scaleUpper - $scaleLower);
        }

        $result = $svg_distance * $angleScale;
        Log::info("SVG Distance: {$svg_distance}, Angle: {$angle}, Scale: {$angleScale}, Result: {$result}, Infield Scale {$infield_scale}");
        return $result;
    }

    private function isPointInPolygon(array $point, array $polygon): bool {
        $x = $point[0];
        $y = $point[1];
        $n = count($polygon);
        $inside = false;
        for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
            if (($polygon[$i][1] > $y) != ($polygon[$j][1] > $y) &&
                ($x < ($polygon[$j][0] - $polygon[$i][0]) * ($y - $polygon[$i][1]) / ($polygon[$j][1] - $polygon[$i][1]) + $polygon[$i][0])) {
                $inside = !$inside;
            }
        }
        return $inside;
    }

    private function handleBattedBall(Game $game, string $type, BallInPlayResult $result, ?string $action) {
        if (empty($action)) return;
        $position = array_map(fn ($p) => round($p, 2), explode(':', $action));
        $battedBall = new BallInPlay([
            'position' => $position,
            'distance' => $this->calculateBattedBallDistance($game, $position),
            'type' => match($type) {
                'B' => 'B',
                'G' => 'G',
                'GDP' => 'G',
                'GTP' => 'G',
                'FF' => 'F',
                'IF' => 'F',
                'F' => 'F',
                'L' => 'L',
                'PF' => 'P',
                'P' => 'P',
                'SAF' => 'F',
                'SAB' => 'B',
                default => null,
            },
            'result' => $result == BallInPlayResult::FIELDERS_CHOICE ? 'O' : $result->value,
            'fielders' => array_map(fn ($p) => $game->fielding($p)?->id, [1, 2, 3, 4, 5, 6, 7, 8, 9]),
        ]);
        $battedBall->player()->associate($game->hitting());

        if ($this->exists) {
            $battedBall->play()->associate($this);
            $battedBall->save();
        } else {
            $this->tempBallInPlay = $battedBall;
        }
    }

    private function log(?string $msg) {
        if (!$msg) return;
        if (!$this->human) {
            $this->human = $msg;
        } else {
            $this->human = "{$msg} {$this->human}";
        }
        $this->humanBuffer = null;
    }

    private function logA(?string $msg) {
        if (!$msg) return;
        if (!$this->human) {
            $this->human = $msg;
        } else {
            $this->human = "{$this->human} {$msg}";
        }
        $this->humanBuffer = null;
    }

    private function logBuffer(string $msg) {
        if (!$this->humanBuffer) {
            $this->humanBuffer = $msg;
        } else if ($msg == ',') {
            $this->humanBuffer = "{$this->humanBuffer},";
        } else {
            $this->humanBuffer = "{$this->humanBuffer} {$msg}";
        }
    }

    public function ballInPlay(): HasOne
    {
        return $this->hasOne(BallInPlay::class);
    }
}

class StringConsumer {
    private string $string;
    private int $index = 0;
    public int $length;

    public function __construct(StringConsumer|string $string) {
        if ($string instanceof StringConsumer) {
            $this->string = $string->string;
            $this->index = $string->index;
            $this->length = $string->length;
            return;
        }
        $this->string = $string;
        $this->length = strlen($string);
    }

    public function __get(string $pos): string {
        return $this->string[$this->index + intval($pos)];
    }

    public function empty(): bool {
        return $this->length <= 0;
    }

    public function consume(int|string $consume) : string|false {
        if (is_string($consume)) {
            if (substr($this->string, $this->index, strlen($consume)) === $consume) {
                $this->index += strlen($consume);
                $this->length -= strlen($consume);
                return $consume;
            }
        } else if (is_int($consume)) {
            $this->index += $consume;
            $this->length -= $consume;
            return substr($this->string, $this->index - $consume, $consume);
        }
        return false;
    }

    public function upto($delim) : string {
        $lim = strpos($this->string, $delim, $this->index);
        if ($lim === false) {
            $result = substr($this->string, $this->index);
            $this->index += $this->length;
            $this->length = 0;
            return $result;
        }
        $result = substr($this->string, $this->index, $lim - $this->index);
        $this->length -= $lim - $this->index;
        $this->index = $lim;
        return $result;
    }

    public function __toString()
    {
        return substr($this->string, $this->index);
    }
}

enum BallInPlayResult: string {
    case SINGLE = '1B';
    case DOUBLE = '2B';
    case TRIPLE = '3B';
    case HOME_RUN = 'HR';
    case ERROR = 'E';
    case OUT = 'O';
    case FIELDERS_CHOICE = 'FC';
}
