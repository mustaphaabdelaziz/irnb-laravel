# Arabic-insensitive player search + phone search speed

Owner decisions, 2026-12-15.

## Problem

1. Typing «ابراهيم» did not find «إبراهيم» (and «انيس» / «أنيس»): the player
   search compared letters exactly.
2. On phones the search felt laggy or broken. The search box used `v-model`,
   which ignores text while the keyboard is composing a word (Gboard / Samsung
   underline it). Nothing was searched until a space or a picked suggestion.
   Each search also rebuilt every chart on the players page.

## Decisions

- **Letters folded:** أ إ آ ٱ → ا, ة → ه, ى → ي, ؤ → و, ئ → ي. Harakat and
  tatweel are ignored. Lower case, and Latin accents folded too. This is the
  same rule `NameNormalizer` already applies to duplicates and equipment names.
- **Scope:** every player search:
  - players list, transactions, subscription lists, manual debts, equipment
    loans (`Player::scopeSearch`);
  - client-side player pickers and filters: `SearchableSelect`,
    `MultiSelectFilter`, subscription page, board members, coaches, training
    groups.
- **Phone speed:** search boxes are bound with `:value` + `@input`, so they
  react while a word is still being composed.
  - On the players list, a search-only change reloads `players` + `filters`.
  - The charts reload once typing has paused 800 ms after the rows arrived.
  - Any other filter change reloads everything, as before.

## Design

- `players.search_name` (text, nullable) holds the folded
  `lastname firstname nickname father grandfather`
  (`NameNormalizer::searchText`).
  - A `saving` hook recomputes it when a name part changes, or on create.
  - When a model was read with narrowed columns, the missing parts are read
    from its row first.
  - The column is `$hidden`.
  - The migration adds the column and fills it for every row.
- `scopeSearch`: each token is folded and matched with LIKE on `search_name`,
  OR raw on `membership_id` and the branch IDs. Tokens drop بن / بنت and the
  nickname's brackets.
- JS: `foldText`, `searchWords` and `matchesWords` live in
  `resources/js/lib/nameKey.js`. `foldText` mirrors `searchText`.
- `useListFilters` takes an optional `quick: { params, only, settle }`.
  - The pending chart reload is cancelled by any new change and on unmount.
  - `PlayerController@index` chart props are closures, so a partial reload
    really skips them.

## Tests

- `PlayerSearchTest`:
  - hamza both ways;
  - ة / ى / harakat;
  - nickname brackets and the بن connector;
  - rename updates `search_name`;
  - narrowed-column rename keeps the other parts;
  - the column is hidden;
  - the migration fills rows written without the model.
- `tests/js/nameKey.test.mjs`: fold, words and matching.
- `tests/js/listFiltersQuick.test.mjs`: which changes count as quick.
- Browser at 390 px: a composed «أحمد» fires the search, which reloads rows
  only, then the charts. «احمد» and «أحمد» find the same 2 demo players.

## Deploy

Migration `2026_12_15_200000_add_search_name_to_players` fills the column. The
deploy runs `migrate`. The desktop app needs a new build to get it.
