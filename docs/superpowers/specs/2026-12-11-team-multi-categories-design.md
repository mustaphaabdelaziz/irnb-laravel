# Teams with several categories — design

Date: 2026-12-11. Owner decisions taken in chat the same day.

## Need

On /teams a team gets exactly one category. The club fields joint teams
(Minimes play with Cadets), so a team must take several categories.

## Owner decisions

- All a team's categories are equal: no "main" category. Shown in category name order.
- Label everywhere: «Équipe A · Cadets + Minimes».
- Match day cancels planned training of every team category (same sport); the
  matches calendar filtered on a team shows the sessions of every team category.
- Roster "only team category" filter lists players of any team category.
- Storage: approach A — link table only, `teams.category_id` dropped.

## Data

- New table `category_team` (`team_id` cascade on delete, `category_id` restrict on
  delete, unique pair, timestamps none).
- Migration copies every `teams.category_id` into it, then drops the column
  (foreign key first). Down: re-adds the nullable column, fills it with each team's
  lowest category id, drops the table.
- `Team::categories()` belongsToMany ordered by category name; `Team::categoryIds()`.
- `Category::USED_IN` swaps `teams` for `category_team` (a category on a team still
  cannot be deleted). `VerifyRegistrations` checks `category_team` joined to `teams`
  for categories of another sport.

## Forms

- Create (/teams) and edit (team page, Settings tab): category select becomes a
  multi-select of the chosen sport's categories, at least one.
- Payload `category_ids: int[]`. Each id must belong to the team's sport
  (`CategoryOwnership`), except ids already on the team (kept even if inactive/legacy).
- Duplicate rule: same sport + same name + at least one shared category → refused
  (`comp.error.team_exists`). Same name with no shared category stays allowed.
- Changing the sport of the create form clears the selection (as today).

## Display

- `Team::labelWith()` → name · categories joined by « + ». Used by competitions,
  games, call-ups, stats filters, game reports filter, match sheets, mail, mission orders.
- Team list, team page, competition page, game page: categories joined by « + ».
- Pages that need ids get `category_ids`.

## Behaviour

- Roster candidate filter: candidate's category id in the team's category ids.
- `TrainingCanceller`: generates the month for each team category, cancels planned
  sessions whose `category_id` is any team category, same branch.
- `GameController::sessions()` (calendar): same set of categories.

## Out of scope

- No change to competitions, rosters, call-ups, suspensions (they work on players).
- Demo seeder keeps one category per team; help shots unchanged except the team
  article text.

## Tests

- Create with two categories; edit replaces the set; empty set refused; category of
  another sport refused; legacy category kept on edit; duplicate with overlap refused,
  without overlap allowed.
- Migration keeps each existing team's category (schema test).
- Label «A · Cadets + Minimes».
- Match day cancels sessions of both categories; another sport's untouched.
- Roster candidates flagged for both categories (filter is client-side: page prop
  `team.category_ids`).
- Category in use through `category_team`.

## Help

Team article (ar + fr + en twins) says a team can take several categories.
