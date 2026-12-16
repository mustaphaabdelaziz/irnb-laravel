# Handouts: free items given to players (uniform, gift)

Date: 2026-12-16 · Status: approved by the owner in chat, awaiting spec review

## Goal

The club gives players things for free: a uniform, a training kit, a gift. The owner wants
to know, for each of these, **which players took it and which have not yet**, with the
same targeting and assignment the subscriptions already have (categories, branches,
statuses, assign all eligible, hand-add), but with no money anywhere.

If a player pays for an item, it is not a handout: it stays an exceptional (or optional)
subscription, as today.

## Current state (2026-12-16, main `b3788f71`)

- **Subscriptions** (`Subscription`, `PlayerSubscription`) target categories
  (`category_subscription`), branches (`branch_subscription`) and statuses
  (`player_status_subscription`). `Player::scopeEligibleFor(Subscription …)` holds the
  eligibility rule once; `SubscriptionController::assign` / `assignOne` put players on a
  subscription. Every row is money (owed, paid, discount, debt).
- The `exceptional` kind is a one-off paid item (a club t-shirt). It counts as debt.
- **Equipment** has an `assignment` rental type (item handed to a player), but it is
  stock-based, one item at a time, with no "who in this category has not taken it" list.
- Nothing tracks a free item across a group of players.

## Owner decisions (2026-12-16)

| Question | Answer |
|---|---|
| Where it lives | A **Handouts tab inside the Subscriptions page** |
| Rights | A **separate `handouts` right** (a kit manager may not see subscriptions) |
| States | **Not taken / Partial / Taken**. No "Returned": items are the player's to keep |
| Season | **None**: one-off, like exceptional subscriptions |
| Several pieces (shirt, shorts, socks) | **Pieces list, tick per piece** for each player |
| Extra info | **Per player row**: date taken, size, shirt number, who handed it, note |
| Getting players on the list | **Assign all eligible + hand-add** (other categories allowed) |
| Players who leave | **Nothing special**: no badge, no return |
| Extras | **Player page block, PDF print with signature column, list filters, Excel export** |
| Targeting | **Per category, branch and status**, same flexibility as subscriptions |

## Design

### Approach

Own tables and own routes (`handouts.*`), never mixed with `subscriptions` /
`player_subscriptions`. No money query (debt, finance, dashboards, reports, branch totals,
exports) has to learn to skip handouts, because handouts are not in its tables.
The eligibility rule is shared, not copied (see §3).

### 1. Data

New tables (one migration):

- `handouts`: `id`, `name`, `details` (text, nullable), `is_active` (bool, default true),
  timestamps.
- `category_handout`: `handout_id`, `category_id` (cascade both). Empty = every category.
- `branch_handout`: `handout_id`, `branch_id` (cascade both). Empty = every branch.
- `handout_player_status`: `handout_id`, `player_status_id` (cascade both). Empty = every
  status but `left`. `left` can never be ticked (same rule as subscriptions).
- `handout_pieces`: `id`, `handout_id` (cascade), `name`, `sort_order`, timestamps.
  A handout has at least one piece; a handout with one piece is a plain single item.
- `player_handouts`: `id`, `player_id` (cascade), `handout_id` (cascade), `taken_at`
  (date, nullable), `size` (string 30, nullable), `shirt_number` (string 10, nullable;
  text so "10A" works), `handed_by` (FK users, nullable, null on delete), `note` (text,
  nullable), timestamps. Unique (`player_id`, `handout_id`).
- `player_handout_pieces`: `player_handout_id` (cascade), `handout_piece_id` (cascade),
  primary key on both. A row means that piece was taken. The "no removing a ticked
  piece" rule is enforced in the app (§4), not by the foreign key, so a handout delete
  cascades cleanly.

Models: `Handout`, `HandoutPiece`, `PlayerHandout`. `Player::handouts()` (has many
`PlayerHandout`).

**State** is computed, never stored:

- `not_taken`: no piece ticked
- `partial`: some pieces ticked, not all
- `taken`: every piece ticked

The list computes it with a count subquery, so the state filter works in SQL and the
page does not load every piece row to filter.

**Auto-fill**: when a row goes from no piece to its first piece, `taken_at` is set to
today (club time zone) and `handed_by` to the current user, unless the request sends
them. Both stay editable. When the last piece is unticked, `taken_at` and `handed_by`
are cleared.

### 2. Rights

- `config/permissions.php`: module `'handouts' => 'handouts'`, with `view` and `edit`
  abilities. Player-page routes `players.handouts.*` map to `['handouts', 'edit']`
  (same pattern as `players.subscriptions.*`). `handouts.print-list` and
  `handouts.export` map to `['handouts', 'view']`.
- The new right starts empty for every role. The owner ticks roles in the role editor.
- No Finance gate: there is no money on any handout screen.

### 3. Shared eligibility

`Player::scopeEligibleFor` today takes a `Subscription`. It reads only
`categories`, `branches` and `statuses`. Change its parameter to a small interface,
`App\Contracts\TargetsPlayers` (methods: `categories()`, `branches()`, `statuses()`
relations), implemented by both `Subscription` and `Handout`. No behaviour change for
subscriptions; their existing tests must stay green unchanged.

`Handout::appliesTo(Player, bool $anyCategory = false)` mirrors
`Subscription::appliesTo`. `Handout::coversStatus()` mirrors `Subscription::coversStatus`
(move the shared body to a trait if it stays identical).

### 4. Routes and controller

`HandoutController` (resource) plus:

- `POST /handouts/{handout}/assign`: adds every eligible player not already on the list,
  as `not_taken`. Re-running it later adds new joiners only; it never removes anyone.
- `POST /handouts/{handout}/assign-one`: hand-add one player; `anyCategory` allowed, the
  branch must still match (same rule as `subscriptions.assignOne`).
- `PUT /handouts/{handout}/players/{playerHandout}`: save one row (ticked piece ids,
  `taken_at`, `size`, `shirt_number`, `note`). `handed_by` is set server-side.
- `DELETE /handouts/{handout}/players/{playerHandout}`: remove a player from the list,
  **only while no piece is ticked**; otherwise a validation error.
- `GET /handouts/{handout}/export`: Excel, same style as the subscription export.
- `GET /handouts/{handout}/print-list`: PDF (mPDF, RTL by locale, see `PdfService`).
- Player page: `PUT /players/{player}/handouts/{playerHandout}` (same payload as above).

Validation (`StoreHandoutRequest`): name required; pieces array min 1, each name required;
`category_ids`, `branch_ids`, `status_ids` optional, `status_ids` never `left`.

Deleting a handout is allowed only while no player has a ticked piece (otherwise error).
A piece cannot be removed from a handout once any player has it ticked; it can be renamed.

Every create, update, delete, assign and row save writes an activity-log entry, like
subscriptions.

### 5. Screens

**Subscriptions menu entry**: shown when the user has `subscriptions → view` **or**
`handouts → view`. The page has two tabs, *Subscriptions | Handouts*, each shown only
with its own right. A user with only the handouts right lands straight on the Handouts tab.

**Handouts list** (`Handouts/Index.vue`): name, pieces count, and counts of
taken / partial / not taken; active filter; search by name (Arabic folding, `whereFolded`).
Icon-only row actions (`IconButton`); `PhoneCardList` on phones.

**Create / Edit** (`Handouts/Create.vue`, `Edit.vue`, shared `HandoutForm.vue`): name,
details, pieces (add, remove, reorder by arrows), categories, branches, statuses (same
pickers as `SubscriptionForm.vue`), active toggle.

**Show** (`Handouts/Show.vue`):

- Header: name, pieces, targeting summary, counts per state.
- Buttons: *Assign all eligible*, *Add a player* (searchable picker, other categories
  allowed), *Print*, *Export*.
- Table: player (fullname, `Player::fullname` format), category, branch, one tick per
  piece, state badge, date taken, size, shirt number, handed by, note, actions.
  A row edits inline; it saves when the user presses its save icon.
- Filters: state (multi-select), category, branch, status, search (Arabic folding).
  The print and export follow the active filters.

**Print list (PDF)**: club header, handout name, date, then a table: №, player,
category, one column per piece (✓ when taken, empty otherwise), size, shirt number, and an
empty **signature** column. Made to be handed out on the field and filed signed.

**Player page**: a *Handouts* block, shown with `handouts → view`, listing each handout the
player is on: name, state badge, ticked pieces, date, size, number, note. With
`handouts → edit` the row is editable in place (same component as the Show table row).
The block does not show when the player is on no handout.

### 6. Translations and help

- All strings in `lang/ar.json`, `fr.json`, `en.json`; Arabic name **«التجهيزات المسلّمة»**
  is a proposal for the owner to confirm (tab label), with *Remise d'équipement* /
  *Handouts*. Flat dotted keys; `npm run i18n:check` must pass.
- One Help Center article (ar + fr + en twins) on creating a handout, assigning, ticking
  pieces and printing the signature sheet.

## Out of scope

- Money of any kind (a paid item is an exceptional subscription).
- A link to Equipment stock (no stock decrease when a piece is ticked).
- A "Returned" state, leaver badges, seasons.
- Per-piece size, number or date (one set per player row).

## Testing

- **Eligibility**: shared scope gives the same players for a subscription and a handout
  with the same targeting; existing subscription eligibility tests unchanged and green.
- **Assign**: adds only eligible, skips players already on the list, never removes; `left`
  players never added; hand-add from another category works, from another branch fails.
- **State**: not_taken / partial / taken from ticked pieces; state filter in SQL matches.
- **Auto-fill**: first tick sets `taken_at` + `handed_by`; untick all clears them; sent
  values win.
- **Guards**: cannot remove a player with a ticked piece, cannot delete a handout with
  ticks, cannot remove a ticked piece from the handout.
- **Rights**: every `handouts.*` and `players.handouts.*` route refused without the right;
  menu entry and tabs follow the two rights.
- **No money leak**: player debt, finance totals and the Subscriptions page totals are
  unchanged after creating and ticking handouts.
- **PDF / Excel**: respond 200 with filters applied (no visual check in tests; check the
  RTL PDF by eye once).
- MySQL: the state subquery runs on MariaDB (see `mysql-dashboard-pipes` lessons).

## Deploy

`php artisan migrate` (new tables only, no data change), then tick roles for the new
`handouts` right. Desktop: new build after merge.
