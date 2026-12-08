# Backlog

Post-v1 design ideas — both engine primitives and plugin-level features. Each entry records locked decisions and the trigger conditions that promote it from "deferred" to "ready for implementation". Items live here until a real-world signal (or explicit user green-light) justifies the work — not preventively.

Released v1 behaviour lives in `spec-v1.md`.

---

# Engine primitives

---

## Plural Forms

**Status:** SHIPPED 1.5.0. Engine + validator + 74 PHPUnit cases live in `plugin/src/Core/Engine/Plurals.php` + `PluralArityError.php` + `PluralFormError.php`. The backlog entry is kept as the locked design + open V2 questions.

### Problem

Editors writing RU/UK content with countable variables have no correct way to express `<число> + <склоняемое существительное>`. Workarounds are all broken:

1. `%N% {язык|языка|языков}` — random pick per render, not number-gated. Silent footgun.
2. Closed pairing `{50|100|150} {фриспинов|FS}` — breaks the moment N becomes a variable.
3. Nested conditionals `{?CountIs1?язык|{?CountUnder5?языка|языков}}` — the "1, 21, 31 except 11" rule needs modulo arithmetic, which `{?…?}` doesn't support, so even this workaround can't be made correct.

The absence of `<число> + <существительное>` constructs in current templates is a symptom of the missing tool, not of missing demand.

### Industry precedent

ICU MessageFormat (`{count, plural, one {…} few {…} other {…}}`), gettext `ngettext`, FormatJS — all treat plural as a first-class primitive precisely because Slavic, Arabic, and Polish content cannot be written correctly without it.

### Locked syntax (per shipped TS implementation)

```
{plural <count>: form1|form2|form3}
```

- **Marker:** literal prefix `{plural ` (with trailing space) is the unambiguous discriminator from synonym `{a|b|c}`.
- **Count slot:** integer literal OR `%var%` reference. The plural pass runs **after** variable expansion, so by the time it executes the variable has already been substituted to its string value.
- **Delimiter:** `:` separates count slot from forms slot. Whitespace around it is permissive.
- **Forms:** pipe-separated. Arity must match the locale's plural family (validated; see arity table below).
- **Forms must NOT contain nested spintax brackets** (`{` `}` `[` `]`). Synonyms / conditionals / permutations inside a form raise `PluralFormError`. Authors who need conditional content in a form must extract it via `#def` and reference the resulting variable in plain form text. (It was `#set` until 3.0.0, when `#set` went back to being a macro — a macro is substituted verbatim and puts the brackets straight back into the form slot.) HTML tags (`<em>`, `<a>`) and `%`-delimited unresolved variables are allowed — only spintax-structural brackets are forbidden.

#### Examples

```
поддерживает %CasinoLanguagesCount% {plural %CasinoLanguagesCount%: язык|языка|языков}
получите %FreeSpinsCount% {plural %FreeSpinsCount%: фриспин|фриспина|фриспинов}
выводы за {plural %PayoutHours%: час|часа|часов}
выполнить отыгрыш за {plural 30: день|дня|дней}
```

EN (2-form):

```
supports %CasinoLanguagesCount% {plural %CasinoLanguagesCount%: language|languages}
withdraw within {plural 24: hour|hours}
```

#### Why colon-delimited (vs the earlier `{plural %N%|forms}` sketch)

The earlier sketch had two structural weaknesses that the colon form closes:

- **Helper-var hazard.** `#set %LangPlural% = {plural-construct}` is a common preset pattern. Under `{plural %N%|forms}`, after `expandVariables` the construct degraded into `{12|forms}` — indistinguishable from a 4-way synonym, silently mis-parsed by the enumeration resolver. The `{plural ... : ...}` shape preserves its prefix through variable expansion, so the pass can safely run after substitution.
- **Literal integers were unauthorable.** `{30|день|дня|дней}` collides with synonym `{a|b|c}` shape. The colon form makes `{plural 30: день|дня|дней}` distinct from any synonym.

### Locked locale model

- Single locale per render call (not per-construct). Locale comes from template post meta `_spintax_locale` (default: site WP locale, falls back to `en` if unset).
- Locale is normalized to base language: `ru-RU` → `ru`, `uk-UA` → `uk`, `pt-BR` → `pt`, `es-419` → `es`. Done by `normalizeBaseLang()`.
- Per-construct override (`{plural:en %N%: …}`) was in the abstract design but is **NOT implemented**. Deferred to V2 if a real mixed-language template need surfaces.

### Locked plural rules (V1)

| Locale family | Languages | Forms | Rule |
|---|---|---|---|
| Slavic 3-form | `ru`, `uk`, `be`, `sr`, `hr`, `bs` | 3 (`one\|few\|many`) | `mod10===1 && mod100!==11` → one; `mod10∈[2,4] && mod100∉[12,14]` → few; else → many |
| Arabic 6-form (3.2.0, spintax-js#88) | `ar` | 6 (`zero\|one\|two\|few\|many\|other`) | `0` → zero; `1` → one; `2` → two; `mod100∈[3,10]` → few; `mod100∈[11,99]` → many; else → other |
| EN-style (default) | `en`, `es`, `pt`, `de`, `it`, `fr`, `nl`, `sv`, `no`, `da`, `fi`, ... | 2 (`one\|many`) | `abs(n)===1` → one; else → many |

BCS (`sr`, `hr`, `bs`) shares the East-Slavic rule exactly on integers, so it reuses that bucket rather than getting its own. CLDR calls its third bucket `other` instead of `many`; positionally it is the same slot. The BCS/East-Slavic divergence is fractional-only, and counts are integers here (a non-numeric slot is erased), so it is unreachable. Script subtags carry no plural grammar — `sr-Latn` and `sr-Cyrl` both normalise to `sr`.

`bg` (Bulgarian) intentionally NOT included in V1 — has a distinct rule from East Slavic. Adds in V2 with its own bucket. `pl` / `cs` / `sk` / `sl` similarly out (4-bucket, different boundaries).

### Edge case behaviour (per shipped 1.5.0)

- **Empty / missing / non-numeric count → entire construct → empty string.** Not last slot. (Earlier draft said "last slot + warning"; reality is empty per the unknown-var-renders-empty engine contract.) Authors who want sentence-erase must gate with `{?CasinoHasFoo?…|}`.
- **Strict numeric:** `trim()` → full-string `^-?\d+$` test → `parseInt`. Rejects `"1,200"`, `"12abc"`, `"08h"`, `"%CasinoFoo%"` that didn't substitute. Comma is empty, not "1".
- **Negative numbers:** `abs(n)`, matching CLDR — `n=-22` resolves the same as `n=22`.
- **Zero:** valid, picks `many` form in RU/UK/BE ("0 языков"), picks `many` in EN ("0 languages").
- **Decimals:** count slot accepts integers only. Decimals fail the strict numeric test → empty construct.
- **Numbers > Number.MAX_SAFE_INTEGER:** undefined behaviour, returns empty.

### Lenient mode (production runtime)

- Renderer catches `PluralArityError` / `PluralFormError` per-block, emits the verbatim block text with **fullwidth braces** (`｛plural N: a｜b｝` — codepoints U+FF5B / U+FF5D) instead of throwing.
- Fullwidth braces survive subsequent pipeline stages: the synonym resolver doesn't see them as ASCII `{}`, so `{plural ...}` doesn't degrade into a random-pick enumeration.
- Strict mode is used by `Validator.php` and PHPUnit so structural issues fail loudly at edit time.

### Out of scope (not even V2)

- Noun declension by case — dictionary problem, not algorithmic.
- Gender agreement — same.
- Number formatting (`1,200 spins` / `1 200 spinов` with NBSP) — adjacent feature, separate ship.
- Full CLDR coverage of ~200 locales — endless moving target.

### Deferred to V2 (separate trigger required per language)

- Polish 4-form (`one|few|many|other`).
- Czech / Slovak (3-bucket but different boundaries from East Slavic).
- Bulgarian (different from East Slavic despite Cyrillic).
- ~~Arabic 6-form (`zero|one|two|few|many|other`).~~ SHIPPED in 3.2.0 (spintax-js#88, the trigger came from the engine family, not a plugin user) — see the rule table above.
- Welsh 6-form, Hebrew 4-form, Latvian 3-form, French (0/1 = singular).
- Per-construct locale override (`{plural:en %N%: …}`).
- Admin UI chip-list helper for inserting plural constructs.

### V2 expansion

V2 locales (Polish 4-form, Bulgarian, Czech / Slovak / Slovenian, Welsh, Hebrew, Latvian, French 0/1=singular) each require their own per-language trigger — don't pre-build. The arity/rule table extension is mechanical, but the test coverage burden compounds, and we should only add a family when we have a real template that needs it.

### Open questions for future community input

- Should locale be settable globally (site-wide default) in addition to per-template? Helpful for single-language sites; redundant for multilingual.
- Should the validator warn or hard-error on unsupported locale tags?
- Three-letter Arabic locales (WordPress ships `ary`, Moroccan Arabic) normalise to `ary`, not `ar`, so they get the EN 2-form rule — consistent with how `pl`/`cs` fall through, but such a site may expect six forms. Raised by the 3.2.0 release review (2026-10-06), not verified on a live `ary` site; a family-wide decision (it would belong in the corpus), not a plugin-only patch.
- Should V2 expansion (Polish/Arabic) wait for explicit demand per language, or batch on first non-RU/EN trigger?
- Number formatting (NBSP separators, locale-aware decimal) — separate primitive or part of plural? Lean separate.

These are deliberately not pre-decided.

---

# Plugin features

---

## ACF / Post-meta Bindings — SHIPPED 2.0.0 / 2.0.1 / 2.0.2 / 2.0.3

**Status:** shipped to WordPress.org 2026-05-12 (2.0.0/2.0.1/2.0.2) and 2026-05-13 (2.0.3). Spec at `docs/spec-acf-bindings.md` is the locked contract.

- **2.0.0** (15:54 UTC, SVN rev 3530118) — feature delivered across 5 phase PRs into main, ~2000 LOC + ~100 PHPUnit cases. Per-post-type bindings to ACF text/textarea/wysiwyg or post_meta keys; template or per_post source modes; save_post p20 + per-binding cron triggers; Bulk Apply via Action Scheduler with WP-CLI fallback; AJAX field discovery; admin Test panel; migration helper for `nested-spintax-for-acf`; full uninstall cleanup.
- **2.0.1** (19:04 UTC, same-day hot-fix PR #6) — 5 reviewer findings + 1 bonus bug, all post-deploy. P1 cross-kind dedup (drop `target.kind` from Tier 4 — ACF + post_meta share `wp_postmeta` row); P1 Tier 5 ACF field_key validation (required + name match via `acf_get_field()`); P2 scope-filter codes (`SKIP_OUT_OF_SCOPE_TYPE` / `_STATUS`) added to `BindingApplier::plan()`; P2 BulkApply stamps `_spintax_binding_last_applied_v_*` only when zero failures; P2 form value preservation via transient flash + redirect-to-form. Bonus: form field renamed `post_type` → `spintax_post_type` to avoid clobbering `$_REQUEST['post_type']` which WP uses to set `$typenow` for menu-hook resolution.
- **2.0.2** (19:30 UTC, docs+UX patch PR #7) — readme.txt FAQ +7 entries (AS dependency, full `wp spintax bindings` CLI reference, 4-layer variable scope, save_post+cron scheduling, manual edit signature semantics, template-edit pre-generation contract + Stale badge, 5-tier reserved-key guard). `BindingsPage::render_action_scheduler_notice()` shows an info notice when AS isn't loaded.
- **2.0.3** (next-day, runtime-guard PR #8) — runtime ACF target validation in `BindingApplier::plan()` (closes a wrong-field-write path that CLI import / ACF-deactivation cycles could trigger; new codes `SKIP_ACF_NOT_LOADED` / `SKIP_INVALID_ACF_FIELD`, 13 total). Cumulative-failure tracking across Bulk Apply chunks via `_spintax_binding_walk_failed_v_<id>` (was per-chunk only in 2.0.1, missed mid-walk failures). Per-binding walk lock `_spintax_binding_walk_lock_<id>` with 1h stale-timeout prevents concurrent walks racing on the cumulative flag. Tooling: `npm run lint:php` moved out of inline package.json into `scripts/lint-php.sh`; `.gitattributes` enforces LF endings.

Tests at 441 (was 309 pre-2.0.0). Plugin Check `--include-experimental` clean for plugin-source files. The "we shipped without Plugin Check / ACF smoke" lesson from 2.0.0 → 2.0.1 is encoded as the four release gates in `docs/release-checklist.md`.

**V2 deferrals (still future work, no trigger yet):**
- ACF repeater / flexible_content row-level rendering.
- REST API surface (V1 is admin + WP-CLI only).
- Block-editor inline editor for `per_post`-mode source (V1 is metabox-only).
- Per-binding locale picker (inherits site locale today).
- ACF Pro `acf_register_field_setting` checkbox in the ACF field UI.
- Visual diff in Test panel (current target vs rendered).

Trigger for any V2 item: a real user request, a project at 301.st / casino-platform that needs it, or the user's explicit green-light. Do not preemptively design.

### Polish: auto-dismiss migration banner after a successful run

**Status:** deferred — minor UX wart, no functional impact. User-flagged 2026-05-15.

**Problem.** `MigrationPage::maybe_render_banner()` shows the "legacy data detected → open migration" admin notice whenever `Migration::has_predecessor_data()` is true and the `spintax_migration_banner_dismissed` option is unset. Predecessor `nested-spintax-for-acf` data is **intentionally never deleted** (non-destructive migration is a locked contract). So after the editor runs the migration successfully, `has_predecessor_data()` still returns true and the banner keeps nagging on every admin page until they manually click "Dismiss" — asking them to migrate data they just migrated.

**Fix options (pick at implementation time):**
1. In `handle_actions()` after `Migration::execute()` succeeds, also `update_option( self::DISMISSED_OPTION, 1, false )` so the banner self-suppresses post-run. Simplest; one line. Downside: a later genuinely-new predecessor binding wouldn't re-surface the banner (acceptable — the Tools page is still discoverable, and re-running migration is explicitly safe/idempotent).
2. Make the banner gate on "predecessor data exists AND at least one predecessor row has no corresponding binding yet" instead of bare `has_predecessor_data()`. Self-clears once everything is migrated, re-appears if new legacy data shows up. More correct, more code (needs a "has unmigrated rows" check reusing `Migration::build_plan()`'s already-migrated detection).

Lean option 1 unless a user actually hits the "added new legacy data after first migration" case.

**Trigger:** bundle into the next bindings-touching patch, or promote if a user complains about the persistent banner.

### Latent: locale absent from render cache key

**Status:** deferred — latent, surfaced during WooCommerce 2.2.0 context-variables work. Not a 2.2.0 regression.

**Problem.** `RenderContext::get_context_hash()` derives the render cache key from the runtime-variable map only. Template `_spintax_locale` meta / site locale drive `{plural …}` output but are **not** part of the cache key. Two renders that differ only by locale — same template, same runtime vars — collide on one cache entry, so whichever renders first wins until the entry rotates. Pre-existing since plurals (1.5.0); harmless on single-locale sites, which is why it stayed hidden.

**Why WooCommerce raises the stakes.** A multilingual WooCommerce store (WPML / Polylang) renders the same product template under multiple locales through identical `%product_*%` runtime vars. With locale out of the key, a product's plural-bearing copy could serve the wrong grammatical forms across languages. 2.2.0 explicitly scopes out multilingual fan-out (non-goal), so this is deferred, not fixed — but recorded so it is not rediscovered as a "Woo bug".

**Fix (at implementation time).** Fold the effective locale into the cache key — e.g. include it in `get_context_hash()`'s hashed payload, or pass it into `CacheManager::build_key()` alongside `template_id` / `version` / `context_hash`. Keep it cheap; locale is a single short string. Add a regression test: same template + same runtime vars + two locales → two cache entries.

**Trigger:** first multilingual/plural WooCommerce (or any multilingual plurals) signal, or bundle into the Phase 2 bindings refactor if the cache-key surface is being touched anyway.

---

### The binding Test panel discloses any post's context to a CAP holder, regardless of what they can view

**Status:** ✅ **FIXED in 2.4.0.** `BindingsAjax::test_binding()` now requires `current_user_can( 'read_post', $post_id )` before returning the rendered preview — the source-agnostic gate the entry below argued for, applied at the Test-panel layer so it covers post/ACF/product context in one place and closes the pre-existing Phase-2 leak alongside the new WooCommerce one. The write path is untouched (it never echoes data back and runs in userless contexts); the CLI `test` command is untouched (shell-trusted). Three regression tests: a CAP-only user is refused a draft they cannot read, allowed a published post, and an editor still previews a draft they can edit. Kept as a record of the reasoning — including why the naive "gate build_for_binding on publish" fix was wrong.

**Problem.** `BindingsAjax::test_binding()` and `wp spintax bindings test` run `BindingApplier::plan()` and return the rendered **preview** to the caller. Render can pull in three data-derived sources — `PostContextSource`, `AcfSiblingsSource`, and (2.4.0) `WooCommerceProductContextSource::build_for_binding()` — none of which gates on the target's status or on the caller's ability to view that target. So a `manage_spintax_templates` holder (a stock Editor by default, who does **not** get WooCommerce product caps) can dry-run a binding against a draft/private post or product ID they cannot open in wp-admin and read its fields — `%post_title%`, an ACF field value, or a product's `%product_sku%` / `%product_short_description%` / `%product_attribute_*%` — back out of the Test panel. Dry-run only (no write), and the write path itself discloses nothing (it writes into the target's own field, which the same user still cannot read). But the project treats "reading a non-published product's context" as a boundary — that is exactly why `build()` has a publish gate for the front-end `[spintax product_id=…]` case — and the Test panel sidesteps it.

**Why the obvious fix is wrong.** Gating `build_for_binding()` on publish status would break the whole point of the write target: pre-generating a draft product's description **before** it is published. With the map gated off, `%product_sku%` would render literally and that broken copy would be written into the draft. The write path genuinely needs the ungated map; it is only the *reflection back to the caller* that leaks.

**Fix (at implementation time).** Gate the disclosure at the Test-panel layer, uniformly across all three sources rather than per-source: in `test_binding()` (and the CLI `test`), require `current_user_can( 'edit_post', $target_id )` before returning the rendered preview — a user testing a binding against a post/product they cannot edit has no business seeing its rendered content. This closes the WC case and the pre-existing post/ACF case in one place, and leaves the write path (cron / save_post / Bulk Apply, which run in userless or already-authorised contexts) untouched. Add a regression test per source: a CAP user without edit rights on a draft target gets an authorisation error, not a preview.

**Trigger:** any report of Test-panel data disclosure, or the next time `BindingsAjax` / the Test panel is touched. Low urgency (CAP defaults to trusted editor/admin roles, dry-run only), but it is a real boundary and should not be rediscovered as a "Woo leak".

---

### Gap: the cross-engine golden corpus runs in no CI

**Status:** ✅ **CLOSED 2026-07-14.** Both directions are wired, so neither side can drift alone:
- this repo — the `conformance` job in `ci.yml` checks out `investblog/spintax-js` and runs its
  WP-free runner against `plugin/src` on every push (160 tests as of 2026-07-19, ~15s, no WordPress
  and no MySQL).
  `build` depends on it, so a parity break blocks the ZIP the release pipeline ships;
- `spintax-js` — the `php-parity` job runs a **changed** corpus against both PHP engines (this
  plugin and the `spintax/core` Composer package), so a fixture cannot land there unless the engines
  it binds already satisfy it. The coupling is deliberate: land the PHP change first, then the corpus.

The entry is kept because the reasoning below is the reason the gate exists, and it is worth not
re-deriving.

**Originally filed:** open — surfaced by the 2.3.3 post-process work (2026-07-13).

**Problem.** The engine now exists in three implementations: this plugin, `@spintax/core` (`W:\Projects\spintax-js`) and the OpenCart port. The only machine check that they agree is the shared golden corpus — `packages/conformance/fixtures/*.json` in the spintax-js repo, driven through *this* engine by `packages/conformance/php`. **No CI runs it**, in either repo. It is a manual gate, which in practice means it runs when someone remembers to run it.

The cost is not hypothetical. The Spanish sentence-opener fix shipped to WordPress.org in the 2.3.2 window with **zero PHP-side tests** — its only guard was a fixture in the *other* repository's corpus, which this repo's CI never executes. Reviewing that commit afterwards turned up three live defects: sentence-punctuation runs being split from the inside in every language (`Wait... what?` → `Wait. . . What?`), broken `mailto:` / `tel:` hrefs, and an opener lead too narrow for `¡¿Qué haces?!` or `<p>¿<a …>`. A corpus run would have caught each one the moment a fixture existed. CLAUDE.md's pre-push checklist and `docs/release-checklist.md` now name the gate — but a checklist is a reminder, not an enforcement.

**Fix (at implementation time).** Add a `conformance` job to `ci.yml`: check out `investblog/spintax-js` (public), `composer install` in `packages/conformance/php`, then run PHPUnit with `SPINTAX_PLUGIN_SRC` pointed at this checkout's `plugin/src`. No WordPress and no MySQL are needed — the Core engine is pure PHP — so it is a ~30-second job on a stock PHP runner. Scope it to changes under `plugin/src/Core/` if the minutes matter. The mirror job belongs in spintax-js too (drive the corpus through a checked-out plugin), so that neither engine can drift on its own.

**Trigger:** just do it — it is one CI job, and the failure mode it prevents has already reached users once.

---

### The plugin's plural diagnostics are locale-blind

**Status:** ✅ **FIXED in 3.0.0** (2026-07-19). The locale is now resolved through the renderer's own ladder — `_spintax_locale`, then the site locale — and threaded into all three callers: the save-time validator (`MetaBoxes::run_validation`), the AJAX preview (which was rendering under the site locale while the real path used the template's), and the **binding** render, where it mattered most: a binding persists what it renders, so a 3-form template applied on a 2-form site was writing fullwidth-braced wreckage into a stored field. `BindingResolver` now carries the source `template_id` out alongside the source text so the applier can resolve the same ladder; `per_post` sources have no template and keep the site locale. The key also became `OptionKeys::META_LOCALE` once it had a second consumer.

Fixing it was a precondition for 3.0.0 rather than a nicety: the new `plural.count-macro` diagnostic would have landed in exactly this dead path and been invisible in WordPress.

**Originally filed:** open — surfaced by the independent review of 2.5.0 (2026-07-18). Pre-existing since 1.5.0; the BCS break is what made it bite.

**Problem.** Two paths that should tell an author "this template's plural block has the wrong number of forms" don't, because neither is given a locale:

- `Validator::validate()` (`plugin/src/Core/Engine/Validator.php:26`) takes `string $locale = ''` and skips the arity check entirely when it is empty (`:245`). Its only content-side caller, `MetaBoxes.php:361`, passes three arguments — no locale. `SettingsPage.php:379` passes one. So the arity diagnostic is effectively dead code in the plugin. `@spintax/core`'s `validate()` surfaces `plural.arity` correctly; the gap is plugin-side only.
- Preview locale ≠ render locale. `MetaBoxes.php:293` calls `process_template( $content )` with no locale, so `Renderer.php:306` falls back to the **site** locale, while the real render path resolves `_spintax_locale` first (`Renderer.php:196`). A template carrying `_spintax_locale=hr` on an `en_US` site previews under `en` — a stale 2-form BCS template previews clean, and a corrected 3-form one previews as fullwidth mush. Exactly backwards from what an author needs during this upgrade.

The 2.5.0 Upgrade Notice tells BCS authors to search their templates for `{plural` **by hand**, and the two surfaces that could have flagged it for them are both locale-blind. That instruction was written correctly for the shipped behaviour, but it is a symptom, not the intended design.

**Fix (at implementation time).** Thread the resolved template locale (`_spintax_locale` → site locale, the same ladder `Renderer.php:196` uses) into both call sites. Extract that resolution into one place rather than duplicating the fallback a third time. Regression tests: a 2-form `{plural}` in a template with `_spintax_locale=hr` must raise an editor-visible arity error, and its preview must render under `hr`, not the site locale.

**Trigger:** the next report of "the validator said my template was fine and the front end shows `｛plural …｝`", or the next time `MetaBoxes` / `Validator` is touched.

---

### Cached output delays the 2.5.0 BCS break past the upgrade

**Status:** open (doc-level) — surfaced by the independent review of 2.5.0 (2026-07-18).

**Problem.** `CacheManager` keys renders on `{template_id}_{version}_{context_hash}` inside a salted group (`:160`) — no plugin or engine version component. So existing BCS renders survive the 2.5.0 upgrade and keep serving the old (wrongly bucketed) output until TTL expiry, a template edit, or a cache-salt bump. The Upgrade Notice reads as though the fullwidth `｛plural …｝` appears **on update**; in practice it appears whenever the cache next turns over, which makes it *harder* to correlate with the upgrade, not easier.

Related to the existing "locale absent from render cache key" entry above — same key, adjacent defect.

**Fix (at implementation time).** Cheapest correct option is to fold `SPINTAX_VERSION` into the cache salt so a plugin update invalidates renders wholesale; that is one line and it makes every future engine change visible immediately. If that is too blunt (large sites re-render everything on each update), the alternative is a one-shot salt bump on engine-behaviour releases, driven from the upgrade routine. Either way, say in the next changelog that the symptom surfaces on cache turnover.

**Trigger:** bundle with the locale-in-cache-key fix — they touch the same key construction.

---

### Gap: the fullwidth-brace degrade is not in the shared corpus

**Status:** narrowed 2026-09-06 — the premise "no fixture contains a fullwidth brace" (from the 2.5.0 review, 2026-07-18) is no longer true: since `c1c2c14` in `spintax-js` (2026-08-18) `render-semantics.json` carries `plural/count-conditional-shown-in-fallback`, which expects the fullwidth-braced block, so the degrade path and the PHP-slice-vs-TS-reconstruct question below are corpus-gated for that shape. What is still **not** pinned is the case this entry was filed for — a **2-form block under `sr`** (arity mismatch, the BCS upgrade symptom). Open for that one fixture only.

**Problem.** Lenient mode emitting a malformed plural block verbatim in fullwidth braces (U+FF5B / U+FF5D) is the **production** path — the plugin renders with `'lenient' => true` (`Renderer.php:310`) and never throws. After 2.5.0 it is also the headline user-visible symptom of the BCS break: every stale 2-form BCS template in the wild now routes through it. Yet no fixture in `packages/conformance/fixtures/*.json` contains a fullwidth brace. That output is pinned only by per-engine unit tests.

It is also the one output where the engines derive the string **differently**: PHP emits the exact source substring, TS *reconstructs* it as `` `{plural ${countRaw}:${formsRaw}}` `` (`render.ts:301`). No divergent case was constructed during review — both operate post-expansion and both preserve raw slices — so this is a coverage gap, not a proven parity break. That is precisely the shape of thing the corpus exists to catch before it becomes one.

**Fix (at implementation time).** One corpus fixture in `spintax-js`: a 2-form `{plural}` under `sr`, expecting the fullwidth-braced verbatim block. Cheap insurance on the path most users will actually hit. The strict-throw half stays per-engine by construction — a fixture has no vocabulary for a thrown exception and `@spintax/core` has no strict mode to throw from.

**Trigger:** next corpus change in `spintax-js`; land it there, not here.

---

### `#def` is not available for global variables

**Status:** open — deliberately scoped out of the 3.0.0 `#set`/`#def` change (2026-07-19), caught in review before it shipped half-built.

**Problem.** `#def` works inside a template but is refused in Settings → Spintax. The refusal is honest rather than arbitrary: global variables persist as a flat `name => value` map (`SettingsRepository::get_global_variables()`, parsed by `Parser::extract_set_directives()`), which records no trace of *which* directive defined a name. A global `#def` would therefore validate, survive in the raw textarea the editor reads back, and then never reach the renderer — `%brand%` would render unresolved, with nothing anywhere saying why. Accepting it would be worse than refusing it, so the save-time validator rejects `#def` with its own message pointing at templates.

For one commit the Settings help text and placeholder advertised global `#def` while the parsing path was still `#set`-only. That is what the refusal now prevents.

**Fix (at implementation time).** Two decisions, neither of them a patch:

1. **Storage.** Either persist the directive kind alongside each global (a schema change to the `spintax_global_variables` option, with a migration for existing flat data), or stop deriving the parsed map from `#set`-only extraction and keep the raw text as the single source, parsing on read.
2. **Layering.** A rolled global has to land somewhere. The roll currently writes into the *local* layer, which is right for a template's own `#def` but wrong for a global — a template-local `#set` of the same name must still win, and two things in one layer resolve by merge order rather than by rule. Decide whether rolled globals join the global layer (and therefore roll before the template's own directives are even known) or stay local with an explicit precedence rule.

Also worth settling: a global `#def` is rolled once per *render*, not once per page or per site. Two templates on one page would each get their own pick — which is probably what an author expects from "global", but it is not what "fixed" sounds like, and the help text has to say so.

**Trigger:** a user asking for a site-wide value that must not vary within a page. Until then the template-level `#def` covers every case the 3.0.0 work was motivated by.

---

### 3.1.0 release review -- deferred findings (2026-09-06)

**Status:** 5 of 6 open -- the Gate D fresh-eyes review of the 3.1.0 engine catch-up found no P1; these are the P2s and notes that were not fixed before the tag. The one finding that was fixed (a budget-truncated child render being cached under its own key) shipped in 3.1.0. Finding 1 was fixed on 2026-09-17 and is on `main` for 3.2.0.

1. ✅ **FIXED 2026-09-17, in both engines** (unreleased here; shipped in `spintax/core` 0.9.0). The fix is the one this entry proposed -- route lengths memoised per name. `names_that_reach_a_cycle()` records one witness edge per name, so `$via` is a functional graph and every route is a tail running into exactly one cycle; `route_lengths()` measures them all in one pass, each walk stopping at the first name already measured, and `cycle_path()` subtracts what it printed. Measured on PHP 8.4, same machine, one cycle of 16,000 names: **6.1 s -> 0.163 s** here, 7.5 s -> 0.18 s in the sibling. Messages are byte-identical (the tail-into-a-cycle counts are pinned by name in the sibling's suite; here the corpus and the 3,000-document differential cover it), and a deliberate off-by-one in the subtraction goes red on both.

   The original finding, kept because the reasoning is what made it findable: *the "(N more)" cap bounds the message, but the walk that computes it is O(route length) per name, so one cycle of N names costs O(N^2): 1000 names is ~1M steps (fine), a 20k-name cycle (~400 KB template) is ~4x10^8. Same in `spintax/core`. Memoising distance-to-cycle per name makes it linear. Trigger: a real template anywhere near that size.* No real template ever hit it -- it was fixed as part of the 0.9.0 catch-up, not because the trigger fired.
2. **Per-block re-expansion in the plural count** (`Validator.php`, `expand_forms_for_counting()`). The 64 KB growth bound is enforced during the pass, but each `{plural}` block re-runs up to 51 passes over its own copy, so 1000 blocks referencing a 60 KB macro that keeps one live reference is ~3 GB of string copying. Authenticated editor only; same in the sibling. Fix: memoise the expanded form list per (macro set, slot text) within one `validate()` call.
3. **Coverage gaps in the plugin suite** (the corpus pins only "answers at all" for these shapes): no 65 KB growth-not-size test (the regression the sibling caught in review), no 15k self-reference one-pass allocation test, no test that the budget closes when an exception propagates out of `process_template_inner()`, no test for `#set %x% = {?flag?a|b}` in a form slot staying silent (`opaque`).
4. **Global NAMES suppress the count, global VALUES could decide it.** `#set %x% = {a|b}` in a template plus a global also named `x`: the template-local `#set` wins at render, but the validator sees the name in `host_names` and stays silent instead of reporting nested brackets. Silence, never a wrong verdict. The plugin has the global values (`SettingsRepository::get_global_variables()`) and could pass them to the walk.
5. **`walk_macro_path()` bails `opaque` on the first `{?`** even when a later reference on the same path carries `[` / `{` -- reference-order-dependent silence. Same in the sibling.
6. **Global-variables page: the nested-brackets advice is unactionable there.** `#set %syn% = {a|b}` + `#set %msg% = {plural 2: one|%syn%}` now errors on Settings -> Spintax (correctly -- it always rendered as fullwidth braces), and the message says "extract via `#def`", which that page rejects (see the entry above). Save is not blocked. Either word the message per surface or land global `#def`.

---

### 3.3.0 release review -- deferred findings (2026-12-08)

**Status:** 3 open -- the Gate D review of 3.3.0 (engine catch-up to `spintax/core` 0.14.x, the verbatim span) found three P2s, all fixed before the tag in `264704d`: a 24,500+ character span left every span encoded (mirrored from `spintax/core` 0.14.2), a span in a nested `[spintax]` attribute vanished, and Settings globals validated spans but rendered them raw. These P3s were deferred:

1. **No cache-format version.** Cached values are now the encoded intermediate text, but `CacheManager::build_key()` and the salt did not change, and nothing flushes on upgrade. A site with a persistent object cache that DOWNGRADES to 3.2.0 serves the tokens as page text until the TTL runs out. Fix: a format constant in the cache group or key.
2. **A second `wp_kses_post` on every cache hit** of a template that holds a span: `finish_verbatim()` decodes and sanitises again (one extra kses call per hit, measured). Before 3.3.0 a hit was a plain string return.
3. **Made-up validator positions.** A diagnostic with no position (line 0, column 0 -- "references itself") gets one once the template holds a comment or a span: `"/# c #/\n#set %a% = %a%"` reports line 1, column 8. Mirrors `spintax/core`; the admin UI shows messages only. The "Mismatched brackets ... at line %d, col %d" text still quotes projection positions, not the author's.

**Gate C not run for 3.3.0** (owner decision, 2026-12-08): the ACF bindings smoke S1-S13 was deferred. The release diff does not touch `src/Bindings`, and a post_meta binding writing a decoded span passed the release smoke. Run S1-S13 before the next X.Y.0, or earlier if a bindings report comes in.
