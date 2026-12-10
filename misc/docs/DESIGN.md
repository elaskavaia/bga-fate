## Architecture

### Definitions

#### General Framework definitions

- **Operation (Simple)** - atomic game action with no sub-operations (e.g. move a token, draw a card)
- **Operation (Complex)** - operation that delegates to sub-operations like OR choice, sequence, etc
- **Effect** - what an ability/card *does* when triggered or played, expressed as operation DSL
- **Precondition** - predicate that must hold before an effect can trigger, expressed as operation DSL evaluated for success/failure
- **DSL (Operation DSL)** - mini-language used in CSVs (effect/precondition columns) that compiles into a queue of operations. Full grammar and examples in [EFFECTS_DSL.md](EFFECTS_DSL.md) (covers both the Op DSL and the Math DSL used in `pre` fields and predicate arguments).
- **Token** - every physical game piece (hero, monster, card, crystal, die, marker); has an id, location, and state
- **Location** - where a token lives (a hex, a deck, a hand, a tableau, supply, limbo); a string key, not a coordinate
- **Token State** - small integer attached to a token (e.g. die face value, timetrack step, card side)
- **Material** - static information about the game, the "rulebook data" vs. runtime token instances
- **Owner** - player color string (e.g. `"ff0000"`), not player id - used in this game to identify players

#### Game specific

- **Hero vs. Player** - Hero is the in-game character; player is the seat. 
- **Limbo** - special location for tokens that exist but aren't on the board yet, or are "out of the game" already
- **Supply** - pool of unowned tokens available to draw/spawn from
- **Tableau** - a player's personal area where their hero card, abilities, equipment, and earned crystals live
- **Grimheim** - the town the heroes defend; a 7-hex cluster, also a location key on town pieces

### Operation-Based State Machine

The game logic is built around an operation-based state machine:

- **OpMachine** (`modules/php/OpCommon/OpMachine.php`) - Core state machine that manages operation queue and execution
- **Operation** (`modules/php/OpCommon/Operation.php`) - Abstract base class for all game operations
- **Operation implementations** (`modules/php/Operations/Op_*.php`) - Concrete operations
- **ComplexOperation** - Operations that can contain sub-operations (delegates)
- **CountableOperation** - Operations that can be repeated a specific number of times

Operations are queued, pushed or inserted in the Machine and executed sequentially based on rank, enabling complex game flows.

### Token Management

- **DbTokens** (`modules/php/Db/DbTokens.php`) - Token storage, notifications, counters, and material-based creation
- Tokens represent all physical game pieces (cards, dice, workers, resources, etc.)
- `dbSetTokenLocation` moves a token and notifies in one call. It always adds `token_id`, `place_id`, `new_state` and `place_from` to the args, and `token_name` / `place_name` / `token_div` (as raw ids) when the message uses them, so callers do not pass those; the client turns the ids into display names.

### Hex Map

- **HexMap** (`modules/php/Common/HexMap.php`) - All hex grid logic: adjacency, distance, terrain queries, pathfinding, and monster movement helpers
- Accessed via `$this->game->hexMap->` from operations and `$game->hexMap->` from tests
- Key functions: `getAdjacentHexes`, `getHeroAdjacentHexes` (Grimheim-aware, for hero interactions), `getReachableHexes`, `getDistanceMapToGrimheim`, `getMonsterNextHex`, `getMonstersOnMap`, `isHeroAdjacentTo`, `getHexesInLocation`, `isOccupied`, `isInGrimheim`

### Game States

State classes in `modules/php/States/` handle different game phases:

- GameDispatch - Main game flow dispatcher
- PlayerTurn - Individual player turn handling
- MultiPlayerMaster/MultiPlayerTurnPrivate/MultiPlayerWaitPrivate - Multiplayer coordination
- PlayerTurnConfirm - Turn confirmation state (Non-Machine state)
- MachineHalted - Error/debug state

### Client-Side Code

TypeScript files in `src/` compile to a single `Game.js`:

- **Game.ts** - Main game class (extends GameMachine), entry point for client logic
- **Game0Basics.ts** - First file in compilation order, basic definitions
- **Game1Tokens.ts** - Token rendering and management
- **GameMachine.ts** - Client-side state machine handling
- **LaAnimations.ts** - Animation utilities
- **LaZoom.ts** - Zoom

SCSS files in `src/css/` compile to `fate.css` with `GameXBody.scss` as the entry point.

---

## Token Naming Convention

Following the project's token naming pattern (`key = supertype_type_instance`):

- `hero_<hero>` - Hero miniature (e.g. `hero_1` = Bjorn)
- `house_<n>` - Town piece (e.g. `house_0` = well)
- `monster_<type>_<n>` - Monster tile (e.g. `monster_goblin_5`, `monster_troll_2`)
- `card_monster_<n>` - Monster card (e.g. `card_monster_12`); type includes `ctype_yellow` or `ctype_red`
- `card_hero_<hero>_<n>` - Hero card (e.g. `card_hero_1_1` = Level I starting, `card_hero_1_2` = Level II upgraded). Odd `<n>` = front (Level I), even `<n>` = back (Level II). Two-sided card.
- `card_ability_<hero>_<n>` - Ability card (e.g. `card_ability_1_3`). Odd `<n>` = Level I, even `<n>` = Level II (flipped side). These are two-sided cards.
- `card_equip_<hero>_<n>` - Equipment card (e.g. `card_equip_1_16`); trailing `_<i>` when the card has count > 1 (e.g. `card_equip_1_17_2`)
- `card_event_<hero>_<n>_<i>` - Event card (e.g. `card_event_1_15_2`) - trailing `<i>` distinguishes duplicate copies of the same card
- `marker_<color>_<n>` - Player marker (e.g. `marker_ff0000_1`)
- `monster_legend_<n>_<level>` - Legend monster tile. 6 legends numbered 1-6 (1=Queen, 2=Seer, 3=Grendel, 4=Surt, 5=Hrungbald, 6=Nidhuggr). `_1` = yellow (Level I), `_2` = red (Level II) - same two-sided pattern as ability cards. `_1` starts in `supply_monster`, `_2` starts in `limbo`. A Legend card is skipped (another card is drawn) while either side of that Legend is on the map ([RULES.md:389](RULES.md#L389) "If you draw a Legend card and that Legend tile is already in play"), so `_1` and `_2` are never on the map together. Stats in `monster_material.csv`. Legends destroy 3 town pieces on entering Grimheim and can swap places with blocking monsters during movement.
- `crystal_green_<n>` - Mana crystal (individual tokens on cards). Also used as stun marker on monsters (Suppressive Fire): a green crystal on a monster means it skips its next movement and the crystal is removed.
- `crystal_yellow_<n>` - Gold/XP crystal (individual tokens on cards)
- `crystal_red_<n>` - Damage crystal (individual tokens on cards and things)
- `rune_stone` - Time track marker (singleton)

Shortening of words:
- Equipment -> equip

Token id helpers: `getPart($tokenId, $i)` and `Material::getPartsPrefix($tokenId, $i)` split ids with a bounds check (never `explode("_", ...)[$i]`). A player's hero is found from the owner color with `getHeroTokenId($owner)`, which reads the `card_hero_*` on `tableau_<color>`.


**Location naming:**

- `hex_<x>_<y>` - Board hex area (e.g. `hex_9_9` = Grimheim)
- `supply_monster` - Monster supply
- `hand_<color>` - Player hand (e.g. `hand_ff0000`)
- `tableau_<color>` - Player area (e.g. `tableau_ff0000`)
- `pboard_<color>` - Player board
- `cards_<color>` - Active cards area
- `deck_ability_<color>` - Ability pile
- `deck_equip_<color>` - Equipment pile
- `deck_event_<color>` - Event deck
- `discard_<color>` - Discard pile 
- `deck_monster_yellow` / `deck_monster_red` - Monster card decks
- `timetrack_<n>` - Time track step slot; actual step tracked as `token_state` on `rune_stone`


### Dice

The "state" of the die token is the dice value (1-6). These side values will map to sides of real die.
- `die_attack_<n>` - Attack die (1..20).
- `die_monster_<n>` - Monster die


---



## Model Classes (`modules/php/Model/`)

Domain model objects wrapping game tokens. Obtain instances via factory methods on `Game`: `getHero($owner)`, `getHeroById($heroId)`, `getMonster($monsterId)`, `getCharacter($id)`.

- **Character** - base class for anything that occupies a hex (heroes, monsters). Provides position, crystals, armor, cover, and damage-resolution helpers shared between heroes and monsters.
- **Hero** - extends Character. Adds owner (player color), tableau/hand access, attribute trackers (strength/range/move/health/hand), action markers, XP gain, and knock-out handling (move to Grimheim + destroy 2 houses).
- **Monster** - extends Character. Adds faction, health, XP reward, and kill handling (remove from map, award XP to attacker).

Faction effects are handled inside `Character` damage resolution: 
Dead faction's rune die results count as hits; Draugr have armor=1.

### Card (`modules/php/Model/Card.php`)

Wrapper around a card token, instantiated on the fly during trigger dispatch. `Op_trigger::resolve()` calls `Game::instantiateCard($card, $op)`, which picks a bespoke subclass when available and falls back to `CardGeneric` otherwise.

- **Card** - base class. Provides id/owner/state accessors, crystal counters (damage/mana/gold), trigger routing (walks the trigger chain most-specific → least-specific and calls the first matching `on<TriggerName>` hook), playability checks, and `useCard` (notify + queue the `r` expression + discard if event).
- **CardGeneric** (`modules/php/Model/CardGeneric.php`) - default class for cards driven entirely by Material data. Implements the standard voluntary trigger flow: matches the Material `on` field, validates the `r` expression has targets, and queues a deduplicated `useCard` op that offers all matching cards in one prompt.
- **Bespoke card classes** (`modules/php/Cards/Card<Type>_<Name>.php`, etc.) - per-card subclasses for cards needing custom behavior (passive effects, complex logic, multiple triggers). Class name is derived from the Material `name` field, e.g. `"Home Sewn Cape"` → `CardEquip_HomeSewnCape`. Override `on<TriggerName>()` hooks; can still delegate to the CSV `r` field via `queue($r)`.

---

## Operation Catalog

Operations are the building blocks of game flow. They are queued in the state machine and dispatched in order.

Kinds: `auto` = server-resolves without player input; `player` = waits for player choice; `main` = counts as 1 of 2 actions per turn; `free` = doesn't consume a main action slot.

### Common Machine Operations 

- `nop` - No-op placeholder
- `savepoint` - Marks an undo savepoint
- `or` - Player picks one branch from multiple choices. Notation: `a/b`
- `order` - Player picks execution order for a set of ops. Notation: `a+b`
- `seq` - Runs sub-operations in sequence. Notation: `a,b` or `a;b` (; is lower op priority)
- `paygain` - Runs sub-operations in sequence. Notation: `cost:effect`
- `counter` - Modify next operation on stack with count from resolving its expression


### Main Game Operations

- `heroDraft` (player) - Pick a hero during setup (Hero Draft option)
- `turn` (player) - Main player turn: pick 2 actions + free actions 
- `turnconf` (player) - Confirm end of turn (undo checkpoint) 
- `turnEnd` (auto) - Reset turn state, queue next player or monsterTurn 
- `turnMonster` (auto) - Advance time track; check win/loss; queue next round 
- `actionMove` (main) - Hero moves up to 3 hexes 
- `actionAttack` (main) - Hero attacks monster within range 
- `actionPrepare` (main) - Draw 1 event card 
- `actionFocus` (main) - Add 1 mana to a card 
- `actionMend` (main) - Remove 2 damage from hero (5 in Grimheim, may target equipment cards too) 
- `actionPractice` (main) - Gain 1 XP (yellow crystal) 
- `useCard` (free) - Unified card activation: offers all playable cards (abilities, equipment, events) from tableau and hand matching the current trigger.
- `shareGold` (free) - Give gold to a hero in an adjacent area (`HexMap::getHeroAdjacentHexes`, Grimheim-aware), or drop it in own/adjacent area (not Grimheim) for `Op_encounter` pick-up. Not inline: entered by clicking the panel gold icon (`getTurnTokenIdUi`, no action bar button). Two steps: target (hero id to give, hex to drop), then amount
- `completeQuest` (free) - Complete the quest of the deck-top equipment card


### Step-by-step Move (`Op_move` step mode)

All hero movement runs through `Op_move` ("up to N areas", the count). It has two interaction styles and decides between them itself (`Op_move::isStepMode`); every move source - the Move action ("[1,N]move" queued by `Op_actionMove`), Maneuver, "Nmove" card effects - gets the same behavior for free:

- **One-click**: pick a destination, the shortest path is walked and the move ends (the last step is final: logs the arrival and fires the closing trigger).
- **Step mode**: the op re-queues itself after each click with the reduced count (data `moved` counts steps taken), letting the player route deliberately - each click is one hop (or a fast multi-hop to a far hex), including back and forth to re-enter areas.

Step mode is on when the hero has a **per-step incentive** (`Op_move::hasStepIncentive`) and the move has no destination filter. A filtered move (`move(locationOnly)` / `move(forest)`) stays one-click unless Wrecking Ball is on the tableau (see below):

- the "Confirm end of movement" preference is on (`Material::MA_PREF_CONFIRM_MOVE`, id 102 in `gamepreferences.json`, on by default) - step mode then applies to every move of that player, or
- Wrecking Ball is on the tableau (moving into occupied hexes is offered per step, see below), or
- the active quest (top of `deck_equip_<owner>`) has `quest_on=TStep`, or is a hardcoded custom step-quest (`STEP_QUEST_CARDS`, e.g. Shield's "enter Ogre Valley" branch), or
- a tableau card reacts per step - a bespoke `onStep` hook (Treetreader II) or declarative `on=TStep`.

Once the loop has started (`moved >= 1`) step mode stays on for the rest of that move even if the incentive disappears - a TStep quest can complete mid-move and leave the deck top, and dropping to one-click there would strand the player with no "End Move" on a non-skippable op.

In step mode each hop is queued as a non-final `Op_step` (fires `Trigger::Step` + encounter); the closing `Trigger::ActionMove`/`Move` fires exactly once, from `Op_move`, on "End Move", count exhaustion, or entering Grimheim. "End Move" is offered only after the first step, preserving the "move at least 1 area" minimum ("[0,N]move" is instead declinable before the first step via skip, mcount=0). `Trigger::Step` is its own root (not `Move`'s parent): every `Op_step` fires it, and a one-click final step fires `Move`/`ActionMove` right after it, so a card `on=TStep` fires once per area entered in both modes and `on=TMove` fires only once per move. Chaining `Move` through `Step` counted the last area twice in step mode (BGA #240884). Because Step and the closing trigger are separate dispatches in both modes, a TStep quest completed on the last hop reveals the next quest before the closing trigger fires, so that quest can complete on the same move (e.g. Belt of Youth, then Tiara in Dark Forest).

**Wrecking Ball (move into occupied hexes)**: with the card on the tableau (itself a step incentive), `Op_move` also offers occupied hexes within the remaining count (not Grimheim, not impassable) as directly clickable targets at every prompt; a distant one auto-routes (walk adjacent first, shortest path). From inside Grimheim (one area) the first step out may itself be the wreck, into any occupied area adjacent to Grimheim, for 1 step. Picking one queues a non-final `Op_step` into the hex (transient multi-occupancy), then `dealDamage` 1 on the occupant via the normal pipeline (armor, a hero's `TResolveHits` prevention window, kill bonus, knock-out; dealt while sharing the hex, so adjacency-only defenders like Queen I are hit), then `Op_c_wrecking` - the push phase, skipped when the damage killed or knocked out the occupant: choose where it goes (the hex Boldur came from is allowed - the pendulum swap; Grimheim is allowed, a hero goes home, a monster enters Grimheim and destroys town pieces) - then the loop continues with the remaining count (BGA #257127). Boldur's own hex is never a target. Works on any movement (designer: "always active"), filtered ones included (Seek Shelter, BGA #235051): the filter limits only where the move ends, so any hex may be crossed or pushed into on the way, but a step is offered only if a filter hex is still reachable from it within the remaining count (`Op_move::canEndInFilter`), and "End Move" only on a filter hex (or when no step is left at all).

`Op_moveStep` survives only as a backward compatibility shim extending `Op_move`: a table already in progress when the merge deployed can hold a "moveStep" row in its machine queue, and an op type with no class fails to instantiate. It maps the old "budget" data field onto the count and forces step mode; resolving one hop re-queues a plain "move", so the type dies out after a single step. Never queue it from new code.

**Attack-or-move disambiguation**: at the turn level an adjacent monster hex can be claimed by both `actionAttack` and `actionMove` (Wrecking Ball). `Op_turn` detects the collision when merging inline targets (the entry gets an `actions` list) and resolves the click by queueing the or-expression `actionMove/actionAttack` with the hex as preset `target` - the player picks via buttons. A sub-op's `skip` entry is not merged, since the turn owns its own "End Turn" skip. Main actions place their own action marker when queued with data `spend => 1` (`AbsOp_action::spendTurnSlot`); card-driven performs (Rapid Strike, Sophisticated, `performAction`) omit the flag and stay free.


### Hero Draft Option

Game option `103` -> `var_hero_draft` (multiplayer only, `Game::isHeroDraft()`). A hero's color is fixed (`Game::getHeroColor`), so the player color follows the picked hero.

- Off: `setupGameTables` assigns colors from `getHeroOrder()`, creates all tokens, runs `setupHero()` per player, then `startFirstTurn()`.
- On: setup keeps the placeholder colors, creates no color-keyed tokens (`createAllTokens([])`) and queues `heroDraft` for the first player. `Op_heroDraft` swaps colors with an undrafted holder of the hero's color (they own no color tokens yet), calls `reloadPlayerColors()`, `createColorTokens()`, `setupHero()`, then queues the next undrafted player or calls `startFirstTurn()`, and sends the full client reload (`sendReloadAllNotification`). No undo before the turn 1 savepoint.
- Until a player picks, `getHeroNumber($owner, false)` is 0 and `getAllDatas` sends `heroNo` 0; the client builds only the panel miniboard ("Choosing a hero") for that player, no tableau or hand. `Op_heroDraft` hides Undo (`ui.undo` false); `PlayerTurn::getArgs` copies `ui.undo` to the public args only when an op sets it, so waiting players hide it too.

### Monster Die Variant

Optional difficulty toggle (game option `102` → `var_monster_die`). When on, `Op_turnMonster` queues `rollMonsterDie` ahead of the existing move/attack ops. The roll outcome lives on the `die_monster` token while it sits on `display_monsterturn`; readers consult `Game::getMonsterDieSide()`, which maps the die's state to one of `maneuver_1`, `maneuver_2`, `attack`, `push`, `charge`, `ambush`. `Op_endOfMonsterTurn` sweeps the die back to `supply_die_monster` so the side never leaks into hero-turn code.

Effect dispatch splits two ways:

- **Passive** (`attack`, `charge`) - handled inline by existing ops that already check `getMonsterDieSide()`. `Op_monsterAttack::getMonsterStrength` adds +1 strength when the side is `attack`; `Op_monsterMoveAll` grants rank-1 monsters one extra step when the side is `charge` (it does **not** stack with the skull-turn charge).
- **Active** (`maneuver_*`, `push`, `ambush`) - `Op_rollMonsterDie` queues a one-shot handler that runs before `monsterMoveAll`:
  - `Op_monsterDiePush` - every hero adjacent to a monster moves one hex along the per-hex `dir` tag via `HexMap::getMonsterNextHex`. Stay-put if the destination is occupied, off-map, or impassable for the hero (mountain/lake without a named location). A push is not a move action: `Operation::pushCharacter` fires `Trigger::Step` for the pushed hero's owner (entering an area counts for quests) but never `Move`/`ActionMove` (BGA #240644). The trigger carries `push: true` so "you move" abilities can skip it (Treetreader II heal; designer: a push "is not an active movement", FORUM.md:3352). Wrecking Ball pushing a hero goes through the same helper.
  - `Op_monsterDieAmbush` - queues one `spawn(goblin)` per hero not currently in Grimheim. `Op_spawn` lets the player pick the adjacent free hex (RULES.md "Ambush": heroes place the spawned monster); empty supply or fully-blocked rings are silent skips.
  - `Op_monsterDieManeuver(cw|ccw)` - iterates heroes in player order; for each hero, all currently-adjacent monsters rotate one ring position simultaneously using `HexMap::rotateAroundCenter`. Within a hero's group, monsters do not block each other (lift-then-place via `HexMap::moveCharacterOnMap`); only another hero, off-map, or Grimheim affects the result. Rotating into Grimheim triggers the standard monster-enters-Grimheim destruction path. A monster adjacent to multiple heroes gets a rotation pass per anchor.


### Card Effect Operations 

These are **generic parameterized operations** used as building blocks to implement card effects.
They are queued by `useCard` after the card is played.
Most are Countable (X = count) and take a target that is either pre-seeded or player-chosen.

See other operations in misc/op_material.csv

**Targeting**: target can be pre-set when queuing (e.g. "self") or left for the player to pick
from a filtered set. 

Common target filters (passed as "parameter" of operation):
- `self` - the acting hero
- `adj` - adjacent character (monster or hero depending on action content, including self)
- `range` - monster within hero's attack range
- `range2`, `range3` - monster within fixed range N (not hero's attack range)
- `any` - any card on hero's tableau
- `equip` - equipment card on hero's tableau

**Filter conditions** (if uses non ident characters quotes needed):
This is additional expression that is evaluated on the target using the MathExpression
engine (`Base::evaluateExpression`). Terms are resolved via `Game::evaluateTerm`:
- numeric rules fields (`rank`, `health`, `strength`, `xp`, ...) resolve via `getRulesFor`
- bareword predicates: `legend`, `not_legend`, `trollkin`, `firehorde`, `dead`, `adj`,
  `closerToGrimheim`, `healthRem`
- `count*` terms dispatch to methods on `Game` (e.g. `countRunes`)

Examples: `'rank<=2'`, `'hp<=2'`, `'rank3+legend'`, `trollkin` (bareword, no quotes needed).

**Not separate operations** (handled as modifiers/hooks on existing operations):
- "Prevent monster from moving" - green crystal placed on monster by `c_supfire`, checked by `monsterMoveAll` (crystal stays until next trigger)

### Cost and Predicate Operations

**Predicates** are stateless guard ops - void the chain when their condition fails:

- `on(EventXxx)` - runtime event gate (matches the trigger that fired)
- `in(Location)` - hero is on a hex matching `loc` or terrain (e.g. `Grimheim`, `forest`)
- `adj(Location)` - hero is adjacent to such a hex

**Costs** start with `spend` (e.g. `spendUse`, `spendMana`, `spendXp`). They also void on failure (e.g. `spendUse` voids if the card was already used this turn), so they double as guards.

**Placement rule**: predicates and costs must be the **leftmost** element of a paygain chain (predicates fist). `Op_paygain` pre-flights for void state, but any sub that runs before a void one has already applied its side-effects. Left-anchor to fail fast.

Examples:

- `spendUse:spendMana:gainAtt_move` - once per turn, pay 1 mana to gain +1 move
- `on(TActionAttack):2spendMana:2addDamage` - during attack, pay 2 mana for +2 damage
- `in(Grimheim):2spendXp:upgrade` - in Grimheim, pay 2 XP to upgrade


### Trigger System

Cards declare when they can be activated via the **`on`** field in Material. At key gameplay moments, an operation calls `$this->queueTrigger(Trigger::Xxx)`, which queues `Op_trigger`. The op walks every card on the active player's tableau and hand, instantiates each via `Game::instantiateCard()`, and calls `$card->onTrigger($trigger)`.

If `on` is empty, the card is a free-action play (no "once per turn" cap unless `r` includes `spendUse`). If it's `custom`, the card has a bespoke class under [modules/php/Cards/](../../modules/php/Cards/) handling its own logic. Otherwise it's a `Trigger` enum case from the table below.

**Trigger chain.** Triggers form a hierarchy: `ActionAttack` is a more specific `Roll`; `ActionMove` is a more specific `Move`. Each `Trigger` case has an optional `parent()`, and `chain()` returns `[self, parent, …]`. The chain is matched at two points:

- `CardGeneric::canTriggerEffectOn` - matches the card's `on` field against any trigger in the dispatched chain (so `on=TRoll` fires during a dispatched `ActionAttack`).
- `Op_on` - the `on(EventXxx)` predicate in `r` expressions matches the same way against the `event` data field seeded by `Card::useCard()`.

For bespoke cards with per-event hooks, `Card::onTrigger` walks most-specific → least-specific and calls the first matching `on<TriggerName>()`.

**Dispatch.** `CardGeneric::onTrigger` checks `canBePlayed`, then `promptUseCard` queues (or extends) a single dedup'd `useCard` op per trigger. All cards matching anywhere in the chain share one prompt - e.g. during an attack roll, `on=TRoll` and `on=TActionAttack` cards appear together. After a card is played the prompt re-queues with that card in `excluded` so the player may chain another; a chained prompt skips itself if nothing in it is playable when it comes up (BGA #260457).

**Where triggers are queued (operation → Trigger → description):**

```
Op_turnStart
  → Trigger::TurnStart - at start of player turn (passive start-of-turn effects)
Op_roll
  → Trigger::ActionAttack - rolls initiated by Op_actionAttack (chains through Roll)
  → Trigger::Roll - all other hero rolls
Op_move
  → Trigger::ActionMove - moves queued by Op_actionMove (chains through Move)
  → Trigger::Move - all other movements (card-driven, forced moves, etc.)
Op_step
  -> Trigger::Step - every hop of a hero move (its own root, no parent)
  -> Trigger::ActionMove / Trigger::Move - right after Step on a one-click final hop
     (step mode closes from Op_move instead)
Op_resolveHits
  → Trigger::ResolveHits - before damage is applied to a hero (for damage prevention)
Op_dealDamage
  → Trigger::MonsterKilled - when a monster is killed
Op_turnEnd
  → Trigger::TurnEnd - at end of player turn, after upgrade + mana (Op_upgrade), right before the step 4 drawEvent
Op_turnMonster
  → Trigger::MonsterMove - before the Monsters Move step
Op_gainEquip
  → Trigger::CardEnter - when a card enters play (direct onTrigger call, not via Op_trigger)
```

**Attack action trigger sequence (example):**

```
actionAttack → player picks target → roll dice
  → Trigger::ActionAttack - single dispatch; chains through Roll.
                             One useCard prompt offers every card whose `on`
                             is anywhere in {ActionAttack, Roll} - e.g. Bjorn
                             Hero I (on=Roll) and Trollbane (on=ActionAttack)
                             in one list.
  → resolveHits - converts dice to damage
    → Trigger::ResolveHits - damage prevention cards offered
  → dealDamage - applies damage to monster
    → Trigger::MonsterKilled - if monster died, each matching card reacts
```

Triggered card effects (like `2addDamage` from Master Shot) are queued between the trigger and subsequent operations, so they modify the ongoing action (e.g., adding damage dice before `resolveHits` counts them).

A free-action roll (Throwing Darts, Snipe, Multi-Shot - any hero `roll` with no `endOfAttack` pending) owns `marker_attack` itself and ends with `endOfAttack` flagged `free`: same cleanup (`marker_attack`, `marker_runes`), but no `TAfterActionAttack`, since free actions are not attack actions. `Game::isInAttackAction` (a non-`free` `endOfAttack` queued for the owner) is the shared check: Smiterbiter's pending excess, Nailed Together (`Op_c_nailed`) and Sweeping Strike (`Op_c_sweep`) only apply inside a real attack action (BGA #254509). Without it the marker went stale and a later Windbite `addRoll` rolled against an empty hex (BGA #250666).

### Quest System

Quests are the only path to gain equipment past the starter card. Each row in [card_equip_material.csv](../card_equip_material.csv) carries two extra fields:

- **`quest_on`** - trigger that fires the quest. Empty = player-initiated; a `Trigger` value = trigger-driven; `custom` = bespoke class.
- **`quest_r`** - Op DSL chain (same parser as the active `r` field) that runs on match. Always ends in `gainEquip`.

**Three flavors:**

- *Player-initiated* (`quest_on=` empty). Surfaces as a top-bar **`completeQuest`** free action via `Op_completeQuest`, which lists the deck-top equip card if `quest_r`'s leading gates pass. The chain typically pays a cost (`spendAction`, `NspendXp`, `discardEvent`) before `gainEquip`. Examples: Throwing Darts (`in(forest):spendAction(actionPractice):gainEquip`), Mining Equipment (`3spendXp:gainEquip`).
- *Trigger-driven* (`quest_on=TStep|TMonsterKilled|TRoll|…`). `Op_trigger` walks `deck_equip_{owner}`'s top card and calls `triggerQuest($event)`. Default `Card::triggerQuest` queues `quest_r` when `quest_on` matches the trigger chain. Counter quests use **`gainTracker`** (red crystals on the deck-top card) plus `check('countTracker>=N')` to gate the claim. Examples: Belt of Youth (8 forest steps), Trollbane (5 trollkin XP via `counter(countMonsterXp):gainTracker`).
- *Replacement-reward* (sub-pattern of trigger-driven, `?` makes the chain optional). Player gets a yes/no prompt at trigger time; on accept, the chain runs (typically `blockXp:gainEquip` to forfeit the kill reward in exchange for the card). Examples: Quiver, Helmet, Leather Purse.

**Custom (`quest_on=custom`).** Bespoke `CardEquip_<Name>` class overrides `triggerQuest($event)` and dispatches by hand - used when a single card needs multiple triggers or non-DSL logic (e.g. Shield: enter Ogre Valley OR skip a troll's XP, two different triggers).

**Sweep + reveal.** `Op_gainEquip` moves the card from `deck_equip_{owner}` to `tableau_{owner}`, fires `Trigger::CardEnter`, sweeps any `gainTracker` red crystals back to supply, and reveals the new deck-top.

Math terms used by quest predicates (in `Game::evaluateTerm`): `adj`, `range` (hex distance to context monster), `countTracker`, `countMonsterXp` (base XP + bonus yellow crystals), `countDice`, `countRunes`, `countAdjMonsters`, `countAdjMountains`, `countAdjLegends`, `closerToGrimheim`, `healthRem`. Predicates for `killed(<expr>)` evaluate against the just-killed monster (read via `marker_attack`'s hex), so `killed(trollkin)`, `killed('rank>=3')`, `killed(adj)`, `killed('range>=2')` all compose freely. Known limitation: in a multi-kill the marker has already advanced to the next target, so these predicates can score the wrong monster (see BUG_TRIAGE.md). `countMonsterXp` is not affected - the kill path passes the monster explicitly.

### Hero Attribute Trackers

Hero attributes (strength, range, move, health) are stored as tracker tokens in the DB: `tracker_{attr}_{color}`.

**Token IDs:** `tracker_strength_{color}`, `tracker_range_{color}`, `tracker_move_{color}`, `tracker_health_{color}`

**How it works:**
- `Hero::recalcTrackers()` - recomputes all trackers (incl. `hand`) from base card values (tableau cards). Called at setup, end of turn and `Op_upgrade` (runs after the turn-end reset).
- `Hero::recalcTrackers($baseBefore)` - mid-turn form: pass `calcBaseTrackers()` taken before the tableau changed, and only the base delta is applied so this turn's bonuses survive (`Op_gainEquip`, quest rewards). Any mid-turn tableau change must use this form.
- `Hero::incTrackerValue($type, $delta)` - bumps a tracker mid-turn (e.g. Flexibility: `$hero->incTrackerValue("move", 1)`)
- Public getters (`getAttackStrength()`, `getAttackRange()`, `getMaxHealth()`, `getNumberOfMoves()`) read from trackers
- Base computation methods (`calcBaseStrength()`, `calcBaseRange()`, `calcBaseMove()`, `calcBaseHealth()`) derive values from tableau cards

**Lifecycle:** trackers are created per hero in `setupGameTables`, set to base values via `recalcTrackers()`, may be bumped mid-turn by card effects, and reset at end of turn in `Op_turnEnd`.

---

## Client-Side DOM Structure

The client renders tokens by placing them inside DOM elements whose `id` matches the token's `location` field. Knowing the location → DOM mapping is essential when adding new UI areas.

### Hex Board

- `map_area` - Container div for the entire hex grid
- `hex_{q}_{r}` - Individual hex cell (e.g. `hex_9_9` = Grimheim)

Hexes use pointy-top axial coordinates, center at (9,9), radius 8. Tokens placed at a hex location become children of that hex's div. Hexes get class `.active_slot` when they are valid move targets. First row is 1.

### Player Areas

- `player_areas` - Wrapper for all player zones
- `tableau_{playerColor}` - Individual player zone (tableau)
- `hand_{color}` - Player's private hand of event cards
- `discard_{color}` - Player's discard pile
- `deck_event_{color}` - Player's event draw pile on tableau
- `deck_ability_{color}` - Player's ability pile on tableau
- `deck_equip_{color}` - Player's equipment pile on tableau

Player board tokens (crystals, cards, markers) should live in `tableau_{color}`. Player-colored tokens use `tableau_{color}` as their location on the server side; the client must map this to the correct DOM element.


### Time Track

The time track is not yet wired to a DOM element. Planned:

- `timetrack_1` - Container for the time track strip
- `timetrack_1_{n}` - Individual step slot (1-10 for short track) - mapped on client side from state of `rune_stone`

The `rune_stone` token lives at location `timetrack_1` on the server. The client needs a matching div per step so the token can be parented there.

### Action Slot Markers

When a player picks a main action, a marker token moves to `aslot_{color}_{actionType}`. These slots need matching DOM elements on the player board.

- `aslot_{color}_{actionType}` - Slot showing which action the player chose (e.g. `aslot_ff0000_actionPractice`)

The slots also act as the main action buttons: `Op_turn` sends `tokenIdUi` = the slot id, so the client marks it `active_slot`; `PlayerTurn.markActionSlots` sets `data-target-id` and, when the action is unavailable, `data-target-err` plus the error in the tooltip "Status" section (`Game.updateActionSlotTooltip`); available actions read "Available", and outside the turn op it reads "Not available right now".

### Supply / Off-Board Locations

These locations hold tokens that are not on the map. They should have a hidden or off-screen DOM element so token parenting doesn't break.


- `supply_die_attack` - Attack and damage dice pool
- `supply_die_monster` - Monster die pool
- `supply_crystal_green` / `supply_crystal_red` / `supply_crystal_yellow` - Crystal supply pools. **Unlimited**: the 50 per colour in `token_material.csv` is the physical component count, not a game limit, so `effect_moveCrystals` mints the shortfall when a pool runs dry and ids can run past `_50`.
- `supply_monster` - Undeployed monster tiles. A monster token in here must hold no crystals - they are parented to the token and would otherwise ride back onto the board on the next spawn. `Monster::moveTo` sweeps on the way out; the kill and Grimheim paths sweep on the way in.

- `deck_monster_yellow` / `deck_monster_red` - Monster card draw piles
- `display_monsterturn` - Drawn monster cards during reinforcement (cleared at start of next monster turn); state 0 = placed, state 1 = skipped (grayed out)

- `oversurface` - Transparent overlay for phantom token animations (pointer-events: none)
- `limbo` - Off-screen sink for tokens not yet placed

### Tooltips

- Names come from material; `showtooltip=0` turns a tooltip off. Explanation text that only the UI needs is built in
  `Game.updateTokenDisplayInfo` / `getDynamicTooltip`, not added to material CSVs (that is server payload).
- `placeTokenServer` re-runs `updateTooltip` on the token and its location after every move, so per-token text must come
  from material or `updateTokenDisplayInfo`, not from a one-off setup call.
- Player-scoped locations (`deck_*_{color}`, `discard_{color}`) are skipped by `getAllLocations`; setup calls `updateTooltip` for them.
- Crystals render 0x0 inside buckets: on characters the parent tooltip lists them (`getCrystalInfo`), in the supply the bucket
  (`supply_crystal_*`) carries the tooltip.
- `imageTypes` from `updateTokenDisplayInfo` also becomes the element's DOM classes; to change only the tooltip image,
  override in `getTooltipHtmlForTokenInfo` (supply buckets do this, their classes carry the pile counter badge).
- Elements covered by a tooltipped element on top (ability/equip deck under its top card, time track under its slots) need none.

---

## Game Log Style

Log messages use the hero name (e.g. `${token_name}`) instead of `${player_name}`. This matches the cooperative/thematic feel - the game narrates what characters do, not what players do.

Pattern: **"Character" does "stuff"**
- `${token_name} moves to ${place_name}`
- `${token_name} attacks ${token_name2}`
- `${token_name} gains ${count} gold`

Use `char_name` (character name) instead of `token_name` when the subject is the hero but the token being moved is something else (e.g. crystals): `${char_name} gains ${count} gold`.

Hero names are colored via `tc` field in material (e.g. Bjorn = green, Alva = blue). The client wraps them in a `<span>` with the hero's color using `getTokenPresentaton()`.

---

## Key Technical Decisions

1. **Cooperative game**: All players win or lose together. No hidden scoring. The `is_coop: 1` flag is already set in gameinfos.
2. **Player order**: Fixed order, chosen at start. All players act each round, then monsters act.
3. **Hex board representation**: Store adjacency as a PHP array (or JSON data file). Do not try to compute hex math - the board is irregular with named locations.
4. **Monster movement**: Pre-compute paths from each board edge to Grimheim (following arrows + roads). Store as lookup table.
5. **Crystals as counters**: Gold/experience and mana are tracked as individual crystal tokens.
6. **Damage tracking**: Damage on heroes/monsters tracked using red crystals (`crystal_red`), same as the physical game's "damage dice" which are just counters. No separate damage tokens needed.
7. **Card effects**: Implement as operations. Each unique card effect gets an operation class or a parameterized generic operation.
8. **Undo support**: Use existing DbMultiUndo infrastructure. Allow undo within a turn (before confirming end of turn). Savepoints are written only at barriers - game setup (written IMMEDIATELY in the setup request via `customUndoSavepoint(..., immediate: true)`, because the deferred flush never runs there and in solo nothing re-anchors until turn 2; see BGA #238872), the seat switch in `OpMachine::dispatchOne` (multiplayer; only for an op that waits for its owner's input, so a teammate's automatic trigger never takes the turn or drops the active player's undo, BGA #240644), `Op_turnStart` in solo from turn 2 on (no seat switch there, so undo would otherwise cross the monster turn), and immediately after information is revealed (event draw, attack dice, monster die, end-of-turn demote, quest completion or an upgrade gaining an ability revealing the next pile card - BGA #251077). A barrier drops that player's earlier snapshots and is anchored *after* the reveal, so a roll or a drawn card can never be rewound, only the decisions taken since. Snapshots are per player and normally taken at end of request (see `Game::customUndoSavepoint` / `doCustomUndoSavePoint`); the `immediate` flag is reserved for spots where nothing random or interactive sits between the call and the intended rewind point.
9. **Monster AI**: Fully deterministic (no choices for monsters), so monster turn can be auto-resolved on server. Client just animates notifications.
10. ~~**Event deck exhaustion**~~: See Assumptions section.
11. **Statistics**: Defined in `stats.jsonc`, all `game_*` (auto-initialized to 0). Player stats are incremented live at the effect via `Game::incPlayerStat`, which ignores colors with no player row (monsters); `game_monsters_killed` passes `updateTableStat` to also bump the table total. End-of-game table stats are only `set` in `Game::handleEndOfGame`, which can run twice per game. DbMultiUndo snapshots the `stats` table, so undo rewinds stats with the board.

### Card effect text

Card `effect` text in CSVs is the canonical, designer-facing description of what the card does. For cards whose **top-level rule is `Op_or`**, the `effect` column contains an HTML `<ul><li>…</li></ul>` list, with one `<li>` per OR branch. `genmat` consumes the list and emits per-choice translatable strings into `Material.php`, used by `Op_or` to label choice buttons.

**In scope**: cards whose top-level rule operator is `/` (Op_or). Examples: Flexibility I/II, Treetreader I/II, Bloodline Crystal, Home Sewn Cape.

**Out of scope (for now)**: cards with nested OR (e.g. Stitching `spendUse:(heal/repair)`, Ring of Au `spendDurab:(heal/dealDamage)`). They keep auto-derived button names until we extend markup to inner-OR cases.

#### Markup syntax

- Wrap each choice in a `<li>...</li>` tag inside the `effect` field, in OR-branch order. The surrounding `<ul>...</ul>` is recommended for client rendering but not required by the generator.
- `<li>` tags are flat - no nesting, no attributes.
- `<li>` content may include existing inline icon codes (`[MANA]`, `[DAMAGE]`, etc.) and other inline HTML.
- Text outside the `<li>` items (preamble, trailing passive sentences, connectives) is allowed and is treated as non-choice text.

The same rule applies generically to any translatable field that contains `<li>` markup: `genmat` extracts each `<li>` content as a numbered sub-field. For card effects this is OR choices; the mechanism is field-agnostic.

#### Translation

Two translatable artifacts per OR-card:

- **The full `effect` string**, including the `<ul><li>` tags. Translators translate text and keep tags intact (same convention as keeping `[MANA]` icon codes today). Used by the client to render the card description.
- **Each `<li>` content** as a separate translatable string. Used by `Op_or` for choice button labels.

Cards without a `<ul>` block (single-effect cards, non-OR rules) translate the `effect` string as one unit - no per-choice strings emitted.

#### Semantics - what goes where

- **Inside `<li>`**: short, self-contained description of one choice. Should make sense as a button label. Typically cost + outcome (e.g. `2[MANA]: Move 1 area`).
- **Outside `<ul>`**: passive text (effects that always apply, not tied to a choice), shared preamble. Translated as part of the full `effect` string; never used by the server.
- Inline-OR prose ("Move into a forest area, or move out of a forest area.") must be rewritten as a list to be in scope. We control the text.
- **Flavor text** stays in the `flavour` column. Never inside `effect`.

Trailing periods inside `<li>` are not needed in the source - the list visually delimits items. Authoring convention: omit trailing punctuation inside `<li>`. Passive sentences outside `<ul>` keep their punctuation.

#### Worked examples

Flexibility I - three choices, no non-choice text:
```
<ul><li>1[MANA]: Move +1</li><li>2[MANA]: Attack range +1 this turn</li><li>2[MANA]: Add 2 damage to your attack action</li></ul>
```

Treetreader I - rewritten as list:
```
<ul><li>Move into an adjacent forest area</li><li>Move out of a forest area</li></ul>
```

Treetreader II - list plus a trailing passive sentence:
```
<ul><li>Move into an adjacent forest area</li><li>Move out of a forest area</li></ul>Each time you move into a forest area, heal 1 damage.
```

Home Sewn Cape - passive preamble, then list:
```
Add 1 [MANA] here every time you roll a [RUNE].<ul><li>2[MANA]: Move 1 area</li><li>3[MANA]: Prevent 2 damage</li></ul>
```

#### Generated artifacts

For an OR-card with a `<ul>` block, `genmat` emits in the card's Material entry:
- `"effect" => clienttranslate("…full string with tags…"),` - full text preserved verbatim, used by the client to render the card description as a list.
- `"effect_1" => clienttranslate("1[MANA]: Move +1"),` - first choice text.
- `"effect_2" => clienttranslate("2[MANA]: Attack range +1 this turn"),`
- … one per `<li>`, indexed from 1.

Indices are **1-based** to match natural human counting ("choice 1", "choice 2"). Internal `Op_or` branch index `i` maps to `effect_{i+1}`.

For a card without a `<ul>` block:
- `"effect" => clienttranslate("…"),`
- No `effect_N` emitted.

#### Validation (genmat)

If a translatable field contains `<li`, `genmat` must find at least one closed `<li>...</li>` pair, otherwise it fails the build with a clear error.

Genmat does NOT validate that the `<li>` count matches the OR branch count in the `r` expression - that's a runtime concern (`Op_or` falls back to auto-name if `effect_$i` is missing).

## Overview of card effects

Card effects are categorized by card type (Ability, Equipment, Event) and how they interact with the action economy.

**1. Activated / Free Action Effects (Abilities & Equipment)** - used as free actions any time during your turn (outside a main action, unless the card says otherwise).

* *Once-per-turn limit*: enforced explicitly via `spendUse` in the card's `r`, not implicit. `spendUse` voids off the manual event; trigger-time effects (Quiver, Bloodline Crystal add-damage) use `spendUseTrigger`, which shares the same used flag. Cards without `spendUse` (damage-prevention equipment, bespoke `r=custom` classes, "any number of times" cards) are unlimited.
* *Mana-activated*: pay mana to trigger, e.g. `spendMana:addDamage`.
* *Action modifiers*: used inside another action - e.g. add damage after the attack roll.

**2. Triggered / Reactive Effects** - fire automatically or play in response to a game event, especially during the Monster Turn.

* *Damage prevention*: triggers on `TResolveHits`. These cards typically omit `spendUse`, so they fire each time you take damage.
* *Reaction events*: event cards with an `on=` trigger (e.g. `TMonsterMove`) - playable from hand during that window only.

**3. Static / Persistent Effects** - always-on modifications to base stats or rules.

* *Rule changes*: e.g. Embla moves 4 instead of 3; permanent strength bonuses from equipment on the tableau. Computed by `Hero::calcBaseStrength/Range/Move/Health` and stored in attribute trackers.
* *Mana regeneration*: end-of-turn refill, applied in `Op_upgrade` (after the upgrade or its skip).

**4. Instant / One-Time Effects (Events)** - drawn into hand, played from hand, discarded after resolving.

* *Immediate resolution*: play, resolve `r`, discard.
* *Flexibility*: any number per turn, outside a main action.
* *Conditional*: some events have an `on=` trigger and only play during that window - same mechanism as triggered abilities.

**5. Replacement Effects** - replace one outcome with another; rare, used for specialized hero builds.



## Open questions for the designer

> **Note on forum sources:** authoritative answers in `misc/docs/FORUM.md` come from the **Fryxelius brothers** - **Jonathan Fryxelius** = BGG `Lord_Aethan` (user `430700`), the game designer; and **Jacob Fryxelius** (user `430994`), also part of the publishing company, whose posts are tagged 🎲 *DESIGNER - confirmed*. Treat answers from either as official rulings.

These are questions we'd like to put to the designer on BGG. Each lists our current working assumption, why we're asking, and any partial information found in the forum.

1. **If Embla is knocked out by the remaining unprevented damage from an attack she Riposted, is the 2 damage still dealt to the attacking monster?**
   - *Current assumption:* yes - Riposte's "prevent + deal damage" resolves as a single effect at the moment the attack hits, so the monster takes 2 damage even if the unprevented remainder knocks Embla out.
   - *Why it matters:* affects ordering in `Op_monsterAttack` - do we apply Riposte's outbound damage before/after the hero's knock-out check?
   - *Forum:* Riposte is discussed in [BGG 3650916](https://boardgamegeek.com/thread/3650916) (once per attack; prevents + deals damage) and [BGG 3649944](https://boardgamegeek.com/thread/3649944) (self only). A related ruling at [BGG 3425406](https://boardgamegeek.com/thread/3425406) notes *"if Embla can kill a trollkin in a defense situation, that may alter the trollkin support in a subsequent attack against her"* - confirming defensive damage is dealt during attack resolution - but the specific "Embla knocked out mid-Riposte" case is not addressed.

## Rule clarifications (resolved with designer)

1. **Queen of the Hill I/II - the movement is the tactic, damage is thematic**: "Deal X damage to an adjacent monster and switch places with it." Clarified by the designer: the movement is a maneuver - Embla appears behind the monster and gently pushes them down the hill, which is what deals the damage thematically. Consequences:
   - The hero **always moves** into the target hex, even if the damage kills the monster (no "stay put on kill" fallback).
   - The target hex must be one the hero could legally enter - mountain-adjacent monsters are not valid targets (unless Fleetfoot II is in play, where the hero can enter mountain areas). Enforced by `Op_c_queen::getPossibleMoves()` filtering on `HexMap::isImpassable($hex, "hero")` with `ERR_PREREQ` / "You cannot enter that terrain".

2. **Orebiter - you attack the mountain, not a monster, and it consumes your attack action**: "You may attack adjacent mountain areas. For each damage dealt, gain 1 gold [XP]." Clarified by the designer:
   - Orebiter is activated by spending the **attack action on the player board** - same slot the regular attack action uses. The target is an **adjacent mountain hex**, not a monster. You're rolling dice to hit the gold vein; every point of damage dealt becomes 1 gold [XP].
   - Because the attack action slot is consumed, you **cannot attack monsters with your attack action on the same turn**. Swift Strike (and any other free-action / triggered attack source) is still available - the restriction is on the main attack action only.
   - Adjacency includes the hero's own hex (BGA #238473 ruling): standing on a mountain, the hero may mine it. The gold vein then shares the hex with the attacker, so defender resolution in the attack pipeline (`Op_resolveHits`, `Op_dealDamage`, `Op_addDamage`, the roll announcement) passes the attacker as the `$excludeId` argument of `HexMap::getCharacterOnHex` - an attacker is never its own defender.
   - No mining from inside Grimheim (RULES.md Grimheim isolation - no terrain interaction across the walls, ruled by Victoria): both `Op_c_orebiter::getPossibleMoves()` and `countAdjMountains` bail out when the hero's hex is in Grimheim, even on the border hex next to a mountain. The isolation covers monsters too (ruled by Victoria: no adjacency rule counts anything across the walls): `countAdjMonsters`/`countAdjLegends` share `Game::getAdjacentMonsters`, empty for a hero in Grimheim, and `HexMap::isHeroAdjacentTo` / `getHeroHexesAttackableFrom` ignore Grimheim on both sides.


3. **Sweeping Strike**
Boldur is the center of the "clock", so he sweeps around himself, going clockwise around himself. However, he may only hit a maximum of 2 enemies with this effect, any excess damage after that is wasted. (We actually did have an unlimited version in betatesting, but it was simply too powerful.)
- The damage bullet has no "may" in its card text, so it is applied without asking. Only the sweep prompts. `CardAbility_SweepingStrikeI::onActionAttack` queues the damage effect directly; `r=c_sweep` covers the sweep alone.
- Clockwise order picks the victim, so the sweep prompt is a plain confirm/skip - there is nothing to select.
- A void sweep logs why (`CardAbility_SweepingStrikeI::explainMiss`). Players read the clock as centred on the monster rather than on Boldur, so a monster that only touches the corpse looks like a missed trigger. Kills outside an attack action are excluded - the card never applied there.
- Sweep and pierce damage go through the defender's armor (`Character::applyArmor`), which Eagle Eye II ignores (BGA #251884).
- The 2-enemy cap is enforced by the `spendsExcess` field: `Op_applyDamage` carries it into the kill trigger, and `onMonsterKilled` ignores a kill the sweep itself caused. Without it the sweep re-offers on its own kill and chains until it runs out of monsters, re-hitting corpses that are still on their hex (the kill trigger fires before `Op_finishKill` clears them).

3b. **Smiterbiter's "excess damage" is the remainder, not a parallel claim**
Designer ruling (FORUM.md, "Smiterbiter + Sweeping Strike"): *"if your sweeping strike goes against a second monster, the damage is dealt to that monster, so it isn't 'excess damage'."* Excess is therefore only knowable once the attack action is over, which is why storage cannot happen at kill time:
- `Op_applyDamage` puts a kill's overkill on Smiterbiter as **yellow** crystals (pending), gated on the attacker being the owner's hero and on a non-`free` `endOfAttack` being queued (a free-action roll has no attack action to commit the pool).
- The sweep ops (`Op_c_sweep`, `Op_c_nailed`) put the overkill they spend in `spendsExcess`, and `Op_applyDamage` withdraws that much when the damage lands (the pre-armor amount: damage armor absorbs was still dealt) - after the Queen I refusal guard, so refused damage stays excess.
- `Op_endOfAttack` commits what is left to **red**, capped at 3, and returns the remainder to the supply. Capping at deposit time would let a withdrawal eat damage banked on an earlier turn.
- Yellow because nothing can reach it there: XP is only counted in `tableau_<color>` and `spendGold` is scoped to the host card of its rule. Green would be handed out as free mana by `Op_spendManaAny`, which sweeps every tableau card.

4. **Wrecking Ball**
- he can only push 1 character. However, he can move that character to the area he came from.
-  the strangest thing with this card is that Boldur may push the other character to the area he came from, essentially swapping places with it. With that in mind, he can really get the wrecking ball pendulum going, moving back and forth and really demolish his opponents 
- +1 Move the effect is passive, always active.
- Yes, you may push another hero into Grimheim, giving them 1 damage. We worded this card with "character" rather than "monster" for this purpose. However, you cannot push someone out of there, as Grimheim is not an "occupied area" in that sense. Thematically, think of every character inside Grimheim to be inside one of the houses. Moving into Grimheim will not push anyone inside a building out of the building and also out into the surroundings. Not even Boldur has that force 😛 This way of reasoning will solve a lot of questions regarding Grimheim. If they are in Grimheim, they are inside one of the houses. That's why they are protected against attacks, that's why they cannot attack monsters outside, that's why they mend more effectively, etc.

5. **Event deck IS reshuffled when exhausted** (per Jonathan Fryxelius):
- *"Reshuffle and form a new deck, events never run out"* ([BGG 3479474](https://boardgamegeek.com/thread/3479474)).
- *"if they were to run out, you would simply reshuffle all used cards into a new pile to draw from"* ([BGG 3432147](https://boardgamegeek.com/thread/3432147)).
- Implication: implement reshuffle of the discard pile into a fresh deck when the draw deck is exhausted. Same applies to character/hero decks ("just reshuffle the discarded cards into a new deck" - same thread).
- ✅ Implemented for event decks via `DbTokens::autoreshuffle_custom`, wired in `Game::configureTokenAutoreshuffle`. `Hero::drawEventCard()` calls `getTokenOnTop($deck, /*no_deck_reform*/ false)` so the discard auto-reshuffles when the deck is empty.

6. **Hero card effects CAN push monsters into Grimheim**:
- Jacob Fryxelius on Embla's Sidekick/Kick: *"You can kick it 1 step in any direction that has an available area (no characters)"* ([BGG 3487338](https://boardgamegeek.com/thread/3487338)) - the only constraint is "available area, no characters". Grimheim is not excluded.
- Jonathan Fryxelius on Wrecking Ball: the card was *deliberately worded "character" rather than "monster"* so that it can push characters (including heroes) into Grimheim ([BGG 3431404](https://boardgamegeek.com/thread/3431404)).
- Implication: `Op_moveMonster` (and similar push effects) should allow Grimheim as a destination, subject to standard occupancy rules. Remove any blanket "no Grimheim" filter on monster push targets.

7. **Event discard pile is face up (visible to all players)**:
- Designer confirmed: *"Face up is correct."*
- Implication: render the event discard as a public stack - all players can see the top card / browse the pile.

8. **Stitching may repair heroes OR equipment of other players, as long as that player is adjacent**:
- Designer confirmed: *"Stitching may repair heroes or equipment of other players, as long as that player is adjacent."*
- The "within range 1" qualifier applies to the *owning player*, not the equipment token - so a teammate's equipment is in range if the teammate's hero is in range. Self counts (range 0 ⊂ range 1, [BGG 3528335](https://boardgamegeek.com/thread/3528335)).
- Implication: `Op_repairCard` for Stitching must allow targets in any tableau owned by an adjacent hero, not just the acting player's tableau. **Note**: the **Durability event card** ("Remove all damage from an equipment card") is a separate, no-range effect and still has no explicit cross-tableau ruling - but by analogy it most likely permits any equipment too.

9. **Windbite chains - every rune rolled (including on added dice) adds another die**:
- Designer confirmed: *"It chains and may add more and more dice. Theoretically, you could be asked to roll any amount of dice in the end. This is phrased as rolling extra dice rather than re-rolling the runes, because other cards may use these runes to add damage. So it is important that the rolled runes are not discarded."*
- Implication: implementation must loop - after each batch of added dice is rolled, count new runes and add that many more dice. Critically, **rune results stay on the table** (not discarded/replaced) because other cards consume them for damage.
- **Update our assumption**: replace the "one-shot" model in [Op_windbite](modules/php/Operations/) (or wherever the effect lives) with a recursive add-and-roll loop that preserves rune dice.

10. **Displaced Main Weapons lose all parked tokens - strip them on replacement**:
- Designer confirmed: *"There is no way to get 'old' main weapons back, so their mana / damage / tokens are not relevant if they are replaced. Remove any information-bearing marks or tokens from a displaced weapon."*
- Implication: when a new Main Weapon is placed on top of an old one, the operation must clear any crystals (mana, damage, etc.) and reset any quest-progress/state markers on the displaced weapon - return them to supply.

11. **"Move X" is always "up to X" unless the card says "move exactly"**:
- Designer confirmed: *"The 'do as much as possible' is meant to convey that you don't have to perform all effects in order to play a card, just do what can be done and skip the rest. As for movement, it is always 'up to' that amount of steps unless specifically stated 'move exactly' (which - for now - doesn't occur anywhere in the game). So heroes may move 'up to 3 areas' in their movement action (or 4 areas if they are playing Embla). And if a card lets them move 2 steps, that may be up to 2 steps."*
- Implication: **all** hero-movement card effects ("Move 2 areas", "Move 3 areas", etc.) are optional in magnitude - the player chooses 0..X steps. There is currently no "move exactly N" wording in the game, so we don't need to support a strict variant. This supersedes the earlier assumption that bare "Move X" was mandatory and only "Move up to X" was optional.