# Category age moves: age bands, review page, category history

Date: 2026-12-18 · Status: approved by the owner in chat, awaiting spec review

Owner request: players should move to the next category as they get older, automatically,
but with the option to pick by hand, and nothing moves before the owner decides.

## Owner decisions (2026-12-18)

| Question | Answer |
|---|---|
| How a category's age rule is set | **Age band (min/max age), shifts by itself every season** |
| When moves happen, who confirms | **Review page: proposals pre-ticked, owner confirms with Apply** |
| Player kept on purpose in another category | **Lock per registration**: locked players are never proposed |
| No birthdate / older than every band | **Separate "can't decide" section**; open-top category (Senior) never moves anyone out |
| Two categories of one branch cover the same age | **Overlap allowed; the owner picks per player** |
| Date the move carries | **Season start** (1 Sept with today's setting) |
| Category history on the player page | **Yes, one line per move** (old → new, date, who, proposal or hand move) |
| Money | **Leave alone**: a move never creates, changes or removes a debt |
| Which mismatches are proposed | **Any mismatch, up or down**, arrow shows direction |
| Who may open the page and apply | **Players edit right** (no new right) |
| Reminder | **Menu badge + banner on the Players page** while mismatches exist |

## Current state (main `389fe40a`)

- `categories`: name (+ ar/fr/en), `branch_id`, `is_active`. No age data. Edited in
  `Settings/Partials/MemberCategoriesPanel.vue` (branch tab `categories.show`, or
  `Settings/Categories.vue` for a club with no branches) via `CategoryController`.
- A player's category lives on the branch registration (`branch_player.category_id`,
  model `BranchRegistration`); `players.category_id` is the main-branch mirror.
- `BranchRegistration::booted()` `updated` hook already reacts to a category change:
  `GroupMembership::closeInBranch($playerId, $branchId, now())` ends training-group
  membership. One place for every writer (player form, bulk edit).
- `Season` (`app/Support/Season.php`): start month from club setting `seasonStartMonth`
  (default 9). `Season::current()`, `forStartYear()`, `start()`.
- Status history pattern to copy: table `registration_status_changes`, model
  `RegistrationStatusChange`, service `App\Services\Player\StatusHistory`
  (`record(registration, from, to, on, note, user, origin)`).
- Dev data: football bands are birth-year pairs (Junior 2008–09, Cadet 2010–11, Minime
  2012–13, Ecole 2013–17 overlapping Minime on 2013, Senior the rest). Swimming Minime
  spans 2007–2020: no real band yet. None of this is entered as a rule today.

## Design

### 1. Data (one migration)

- `categories.min_age` and `categories.max_age`: nullable unsigned small ints.
  - Both null → **no rule**: the category is never proposed as a target and its players
    are never proposed for a move.
  - `max_age` null, `min_age` set → **open top** (Senior): nobody is moved out for being
    too old.
  - `min_age` null, `max_age` set → open bottom.
  - Validation: each 0–99; `min_age ≤ max_age` when both set. Overlap with another
    category of the same branch **is allowed** (owner decision).
- `branch_player.category_locked`: boolean, default false, not null.
- New table `registration_category_changes`:
  `id, branch_registration_id (FK cascade), from_category_id (nullable, FK set null),
  to_category_id (nullable, FK set null), changed_on date, user_id (nullable, FK set null),
  origin string(20), timestamps`. Index on `branch_registration_id`.
  `origin`: `review` (applied from the review page) or `manual` (player form, bulk edit,
  any other writer).
- `Category::USED_IN` only checks `category_id` columns, so the new table cannot go
  there; `isInUse()` also checks `registration_category_changes.from_category_id` /
  `to_category_id`, so a category named in history cannot be deleted (it can still be
  deactivated).

### 2. The rule (`App\Services\Player\CategoryPlacement`)

- **Age** for a season = `season start year − birth year` (birth year only; the
  birthday itself does not matter). Season 2026-27, born 2010 → 16.
- **Fits** category C when C has a rule and `(min null or age ≥ min) and (max null or
  age ≤ max)`.
- For the chosen season and branch filter, look at **active** registrations
  (`BranchRegistration::active()`), not locked, whose current category has a rule:
  - current category fits → nothing to propose.
  - no birthdate → **can't decide** (reason: no birthdate).
  - otherwise candidates = active categories of the same branch
    (`Category::forBranch`) that have a rule and fit:
    - exactly 1 → **proposal**, pre-ticked.
    - 2 or more → **choose**: dropdown of the candidates, not ticked.
    - 0 → **can't decide** (reason: no category fits age N).
- **Direction** per row: `up` when the player's age is above the current band's max,
  `down` when below its min. Shown as an arrow.
- A registration in a category with **no rule** is skipped entirely (not even in
  can't decide): with no rule there is nothing to mismatch.
- One query for registrations + players (id, names via `NAME_COLUMNS`, birthdate) and
  one for categories; all matching in PHP. ~300 rows today, no caching needed.
- Public methods: `review(Season $season, ?int $branchId): array` (rows grouped into
  proposals / choose / cantDecide) and `mismatchCount(Season $season): int` (for the
  reminder; counts proposals + choose + cantDecide rows).

### 3. Review page

- Route `GET /players/category-moves` (`players.category-moves`) and
  `POST /players/category-moves` (`players.category-moves.apply`); both behind the
  **Players edit** right through the route-name-derived `permission` middleware (map the
  route names to the players edit ability; superadmin short-circuits as usual).
  Register these routes **before** the `players` resource so `category-moves` is not
  read as a `{player}` id.
- Controller `PlayerCategoryMoveController` (index, apply), Form Request for apply.
- Filters: **branch** (default: all the user may see), **season**: current or next
  (`Season::current()` / `forStartYear(current + 1)`), so the owner can prepare in August.
- Page `Players/CategoryMoves.vue`, three sections:
  1. **Proposed moves**: tick (pre-ticked), player (link to player page), birth year,
     age, current category → target (dropdown of all active categories of that branch,
     preset to the proposal), arrow up/down, lock toggle.
  2. **Choose a category**: same columns, target empty until picked, tick off.
  3. **Can't decide**: player, reason (no birthdate / no category fits age N), link to
     the player page; lock toggle. No tick.
  - Top: "select all / none", count of ticked rows, **Apply** button with a confirm
    dialog ("Move N players to their new category from <season start date>").
  - Phone: `PhoneCardList` cards, same fields.
  - Empty state when nothing mismatches.
- **Lock toggle**: `POST /players/registrations/{registration}/category-lock` toggles
  `category_locked`; the row disappears from the list on reload. The player page shows
  the lock on that registration and can unlock it there too.
- **Apply** (one DB transaction):
  - Input: list of `{registration_id, category_id}`.
  - Server re-checks each: registration active, category active and in the same branch
    (any category of the branch is allowed: the owner may override the proposal).
  - Skips (and reports) rows whose registration changed category since the page loaded
    (stale page): send the current `category_id` with each row and compare.
  - Sets `category_id`; if it is the main-branch registration, the `players.category_id`
    mirror follows through the existing mirror path.
  - **Move date = season start** (`Season::start()`), on the history line only.
    Training groups end the day before Apply is pressed (owner 2026-12-19: a
    mid-season apply must not erase group memberships started since season start;
    same rule for every writer).
  - History line `origin = review`, `changed_on = move date`, user = current user.
  - Flash: "N players moved" (+ "M skipped: changed meanwhile" when any).
- **Money untouched**: no subscription, debt or transaction is read or written.
- **Teams untouched**: rosters are per season (`team_players.season_start_year`);
  next season's roster is built the usual way.

### 4. Category history (every writer)

- The `BranchRegistration` `updated` hook that already closes training groups also
  writes the history line when `category_id` changed:
  `StatusHistory`-style service `CategoryHistory::record(...)`.
- Date and origin come from a small context the review apply sets before saving
  (e.g. `CategoryHistory::during(origin: 'review', on: $date, fn)`); default for every
  other writer: `origin = manual`, `changed_on = today`, user = `auth()->user()`.
- The training-group close uses the same date (today for hand moves, season start for
  review moves) instead of always `now()`.
- Creating a registration does **not** write a line (no "from").
- Player page: a "Category history" list per registration (newest first): date,
  old → new, who, badge "review" / "manual". Shown only when lines exist.
- **Player merge** (`app/Services/Player/Merge`): history lines of the merged-away
  registrations move with them, like status lines.

### 5. Reminder

- Shared Inertia prop (lazy, only for users with Players edit): `categoryMovesCount` =
  `CategoryPlacement::mismatchCount(Season::current())`.
- Menu: new entry under Players, "Category moves" («تغيير الفئات»), with a count badge
  when > 0. Also in Ctrl+K.
- Players index: banner "N players are outside their category's age band → Review"
  when > 0. No banner, no badge at 0.
- In-app only; nothing sent by mail.

### 6. Category setup

- `MemberCategoriesPanel.vue` form: two number fields **Min age** / **Max age**, both
  optional, with a live hint for the current season: "2026-27: born 2010–2011"
  (open top: "born 2010 or earlier"; no rule: "No age rule: never moved automatically").
- List shows the band next to each category (e.g. "15–16", "17+", "—").
- `CategoryController` store/update validate and save the two fields.
- Existing categories start with **no rule**: nothing is proposed until the owner fills
  the bands. No data migration guesses bands from birth years.

### 7. Texts and help

- i18n keys in ar/fr/en (`npm run i18n:check`; no key segment named like a String method).
- Help Center: one article (ar + fr + en twins) "Move players to their next category":
  set age bands, read the review page, lock, apply, history. Screenshots with Arabic
  demo data.

## Out of scope

- Assigning the new category's subscription after a move (owner: leave money alone).
- Changing team rosters or competition squads.
- A scheduled job, notification mail or any automatic move without the owner's Apply.
- Exact-birthday age rules or per-season birth-year tables.

## Testing (feature tests, PHPUnit)

- Rule: fits / up / down; open top never moves out; no rule skipped both ways; age by
  birth year vs season start year; next-season filter shifts ages by one.
- Overlap: 2 fitting categories → "choose" row, not ticked; 0 fitting → can't decide.
- No birthdate → can't decide. Locked → absent. Left registration → absent.
- Apply: sets category, main mirror follows, move date = season start, training group
  ends the day before Apply is pressed, history line `review` with user; stale row skipped and
  reported; category of another branch refused; inactive category refused.
- Hand move from the player form: history line `manual`, today.
- Money: apply leaves subscriptions/transactions tables unchanged (row counts + sums).
- Access: without Players edit → 403 on page, apply and lock; badge prop absent.
- Category in history cannot be deleted.
- Merge moves category history lines.
- Category store/update: min ≤ max, 0–99, both optional.

## Packaging

One plan, one branch (`feat/category-age-moves`), one merge. Migrate at deploy; no
one-time command.
