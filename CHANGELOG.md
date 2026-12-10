# Changelog

## 0.13.0

- The player portal and the public pages have a new look that follows the prototype: a top bar, a side menu, a match card, a pre-match checklist, opponents' details, a full draw with lines between the rounds, and chat bubbles.
- These pages now fill the whole screen, without the theme's header and footer, and fit phones.
- "Viewing as" (demo mode) sits in the top bar and also opens the public site.
- Messaging shows the chat itself, not just a list of matches.
- Your team shows primary players, reserves and the captain's home club in their own cards.
- Fixed: with the BlueWorx theme, the "Override a result" panel was hidden behind its own dark cover and could not be saved.

## 0.12.4

- Teams who know their next opponent early are no longer chased for dates before the round opens. The notice and the match page say when they can start proposing.

## 0.12.3

- The "Main R1 mid-way" preset is now Saturday 8 May at noon, so there are matches to score and a dispute to rule on during the walkthrough. The walkthrough matches what each screen shows.

## 0.12.2

- The presets on the Demo console have their own card, in the shared admin style.

## 0.12.1

- Moving the date on the Demo console no longer signs out the demo Super Admin or Jordan.
- "Go to this date" always uses the date on the slider, even if it is pressed before the page has finished loading.
- Building the preset snapshots late in the season no longer overwrites the earlier ones.
- Saved snapshots can no longer be downloaded by guessing their name.
- The browser tests pass on WordPress 7.2.

## 0.12.0

- M10 Demo console, time travel and handover. New WP-CLI commands (demo mode only): `wp cgc seed` (a whole 2027 season: 12 groups, about 600 teams, players, payments, courses and the hero team Jordan & Riley, or about 2,500 teams with `--scale=full`), `wp cgc simulate --to=<date>` (the draw, proposals, matches, Wedge and typed results, disputes, forfeits, Regional Finals and the Grand Final, all through the plugin's own code, and the same every time for the same seed), `wp cgc time now|set`, `wp cgc golden-tickets draw`, `wp cgc snapshot save|restore|list|build-presets` and `wp cgc reset --yes`.
- New CGC > Demo console (demo mode only): a date slider, ten presets from Entries open to the Grand Final, saved snapshots (going back restores the nearest earlier one), the latest emails, the hero team's story with a sign-in as Jordan, and a reset button.
- Personal data export and erase: Tools > Export / Erase Personal Data now covers CGC players. Erasing anonymises (the player becomes "Deleted player #id") and keeps teams, results and brackets.
- HANDOVER.md is finished: real versus mocked, each mock's interface, shortcuts, data model, how to run the demo and the tests, and the open questions with the default used.

## 0.11.6

- Review fixes. Suspending a tournament now stops sign-ups, payments and match changes, and Open puts back the status it had. No admin can be invited while demo mode is on or from a demo account, and a demo account cannot switch demo mode. The region or tournament an admin looks after is now enforced on approvals, refunds, regions, reserves, groups and the draw. Platform settings save all or nothing. Money totals no longer count payments the provider refunded. The CSV export reads routes in a few queries, so it stays quick at 2,500 teams. Reserves already on entered teams before this version count as approved. Entrants and teams keeps your search, filters and page after a save. Venue dates must be real days, and Venues lists only the chosen tournament. Email set to "Log only" now shows the Email outbox outside demo mode.

## 0.11.5

- In wp-admin the demo role switcher now uses the design system's buttons. The Overview's avatars are the standard size.

## 0.11.4

- The Overview screen now styles its avatars and progress bars the design system way, so the shared admin check passes. No visible change.
- A draw test now waits for each page to load before reading it, so it no longer fails on the faster CI server.

## 0.11.3

- M9 Player, admin and public screens, on top of M8. Every screen of the prototype now has a working page with live data, in deep green and cream with condensed uppercase headings and initial circles.
- Players: a tabbed, phone-first portal with a dashboard (next match with a deadline countdown, team, matches, route status), Next match, Your team, Main draw, 2nd Chance, Leaderboards, Messages, Notifications and Profile.
- Tournament admins: a new Overview control room (numbers, progress per group, latest activity, and links to Communications, Results, Matches, the Handicap queue and Entrants). Entrants and teams replaces Registrations, with search, filters, CSV export, a region picker per team, and reserve players to approve or decline with a reason (the captain is told either way). New Venues screen (date and capacity). The registration funnel is shown on Payments too, and a demo payment reads "Paid (demo)" on Entrants as it does on Payments.
- Communications is the M8 Announcements screen; the separate copy built early in M9 is gone.
- A deadlocked match can now be settled by a coin toss for the winner or by a Committee ruling on timing (the organiser sets the date and course).
- Super Admin: Tournaments (create, suspend, reopen), Admins and users, Billing (a mock), and Platform settings: entry fee (default £150), pro handicap (default +2), 2nd Chance penalty, Grand Final places for every region, and the Payments, Handicap, Email and Wedge mode switches.
- Public site: a "CGC public site" block with the landing page ("Enter your team — £150"), brackets per group and the Regional and Grand Final leaderboards, all drawn on the server.
- Demo mode only: a bar at the bottom of every page signs in as the demo Super Admin, Tournament Admin or Player, or back to the public view.
- Teams are now told when they qualify and when they get a Golden Ticket, and organisers when a reserve joins an entered team.
- Long lists page at full scale: entrants, payments, the handicap queue, matches, overrides, announcements and their read receipts, venues, users and tournaments.
- New column team_members.reserve_approved_at (CGC_DB_VERSION 14). Plugin version 0.11.3, on top of M8 (0.10.1).

## 0.10.1

- M8 Notifications and announcements. Every notification type now has its own email template in templates/emails/ (a theme can override with cgc/emails/<name>.php): opponent drawn, proposal received, date agreed, dates declined, escalation, deadline reminder, result needs confirming, result overdue, dispute, forfeit, match result, advanced, dropped to 2nd Chance, qualified, Golden Ticket, reserve player requested and decided, and announcements. The winner is now told when it advances, and a first-match loser when it drops to the 2nd Chance Bracket. New CGC > Announcements screen: pick an audience (region, group, bracket, round, unplayed with under 72 hours to the deadline, captains only; the filters combine), see how many people it reaches, send it in-app and by email, and see read receipts (who has read it). New notification bell and list in the player portal, with Mark as read and Mark all as read. In demo mode every email, announcements included, is logged in the Email outbox (which now shows the template) and nothing is sent. New column notifications.announcement_id (CGC_DB_VERSION 13). Qualified, Golden Ticket (7 day reply window, a backup if the team also qualifies by playing) and reserve player notifications are ready to call but their screens are not built yet.
- Plugin version 0.10.1, on top of M7 (0.9.1). CGC_DB_VERSION 13.

## 0.9.1

- M7 Finals and Golden Ticket. New screens CGC > Finals and CGC > Golden Tickets.
- Qualification: when the last Main match and the last 2nd Chance match of a group are played, the two winners are sent on by the group's region. A UK or Europe group enters its Main winner and its 2nd Chance winner in that region's Regional Final (made automatically, with its venue and date); a Rest of World group gets a Group Final with the Main winner at home against the 2nd Chance winner (28 Sep to 20 Oct on the 2026 grid, moved on a year for 2027), and its winner is entered in the Grand Final. Each team's route (main, second_chance, golden_ticket, group_final) is stored on the team when it qualifies. It is safe to run again, and the Finals screen has a "Work out again" button. If a result is changed by hand the entries follow, unless scores are already in.
- Regional Final: one round of four-ball Stableford (a team scores its better player's points on each hole, worked out from each player's gross scores and strokes). A 2nd Chance team plays one stroke fewer (a new setting says whether it is every player or once per team; default every player). Ties: points, then the last 9, 6, 3 and 1 holes, then the lower combined index, then a random draw whose seed is stored and written to the audit log when the event is closed. The top places go to the Grand Final: how many is a setting per region (default 2).
- Grand Final: three rounds, each with its own format setting (default four-ball Stableford; a matchplay final for the top two is the other choice), one combined leaderboard, no penalty.
- Golden Tickets: four tickets drawn from UK, Ireland and Europe teams that paid before the cut-off (23:59 on 8 April of the season, editable until the draw), from a stored seed that repeats the draw exactly. The organiser assigns each ticket's Regional Final; the team has 7 days (setting) to answer; an unanswered or declined ticket is reassigned to the next team in the stored draw order. A team that qualifies by playing keeps its playing route; its ticket stays as the backup and is not passed down.
- Review fixes: Regional Finals exist before the Golden Ticket draw so tickets can be assigned in time, and the draw waits for the cut-off; a ticket holder who qualifies elsewhere has the ticket entry set aside at once, and gets the ticket back if the playing place is taken away; a finished event is never changed by a late qualifier, and an event cannot close while a group that feeds it is unfinished; withdrawn and disqualified teams are out of the standings; matchplay rounds need earlier scores and lock once decided; held advances, refund walkovers and rulings on a Group Final now send the right teams to the Grand Final; a Group Final with a new opponent loses its old tee time; closed events keep their stored standings; the Group Finals list shows both team names.
- New tables final_events, final_rounds, final_entries, final_scores; new columns regions.grand_final_places, golden_ticket_draws.order_json and golden_tickets.event_id, offered_at, responded_at, replaces_id (CGC_DB_VERSION 12). New settings second_chance_penalty_scope and golden_ticket_days.
- Plugin version 0.9.1, on top of the 0.8.x rework.

## 0.8.2

- Group-builder tests fixed: they wait for every group card to appear, expect the error message the screen actually shows, and check the published group is not topped up against its own size.

## 0.8.0

- Rework to match Seb's answers (Demo Build Brief section 10). Handicaps (M1): CGC now works the playing handicap out in this order: the WHS index, then the tier allowance applied to the index, then the course handicap from the tee played on the day, then the lowest playing handicap in the match comes off (.5 still rounds up). The old way (allowance on the course handicap) is still a profile setting. A pro's playing handicap is now a setting, default +2 (it was 0), and the 2nd Chance penalty is a setting (default one stroke per player). Both are settings in `cgc_settings` (`pro_playing_handicap`, `second_chance_penalty`). Registration (M2): a player needs a WHS handicap with at least 3 rounds in the last 12 months to enter (an organiser can no longer approve a player without one); an index over 28 is capped at 28 automatically and the player is told in a note on the profile and when saving it; the entry fee per team is a setting (`entry_fee_pence`, default 15000 = £150) used for the charge and the portal; the captain can hand the captaincy to another team member (portal), and an organiser can do it too (CGC > Registrations), both audited as `team.captain_change`. Groups and draw (M3): an organiser sets each team's region by hand (CGC > Groups > Team regions, audited as `team.region`; new column `teams.region_id`, CGC_DB_VERSION 11); the automatic country and "UK teams in turn" region mapping is removed, and teams with no region are left out of the build. Groups are cut into groups of at most 64 per region, the last one smaller; a smaller group is never topped up, plays with byes and can be published under any bye policy (2 to 64 teams); a full group takes no more teams. The random draw keeps teams in the same city or country together in Round 1 where possible and the seed is stored as before. Results (M5): both teams confirm a result (sending the scorecard confirms it for the sender; the other team confirms, or it is confirmed automatically after 48 hours), and the result screen shows who has confirmed. The 24 hour dispute SLA and the 48 hour appeal are gone: the team raises the dispute in the app, an organiser decides with a reason, and the decision is final; a placeholder link to "CGC support's dispute process" (filter `cgc_dispute_process_url`) is shown. The CGC scorecard is the scoring route; "Simulate Wedge result" stays as a demo-only option.

## 0.7.5

- No change to how the plugin works. This release exists to check that the CGC site finds and installs new versions by itself.

## 0.7.4

- M6 review fixes. The draw screen no longer says late entry is "warning only": it now says late entry reserves 2nd Chance Round 2 places for bye teams that lose in Round 2, and the overflow warning says how many are reserved and that an organiser decides any extra ones on CGC > Progression.
- Changing a result by hand now handles a walkover the old winner got only because its opponent's place could never be filled. Nobody played that walkover, so it is undone (along with any later ones like it), the old winner is taken out of the matches it moved on to, and the new winner gets the walkover and moves on instead. A walkover between two real teams, such as one for missing the deadline, still counts as played: it is flagged and left alone, as before.
- Turning "Auto-advance winners" on or off is now recorded in the audit log with the old and new value. If the setting saves but the audit entry cannot be written, the screen says so instead of just "Saved."

## 0.7.3

- M6 Bracket progression and overrides. A final result now moves the winner into the next match, and the loser of a team's first played match drops to the 2nd Chance Bracket; later Main losers are out (a walkover, forfeit, coin toss or double forfeit does not count as playing). The group bye policy is now enforced: exact_size (default) and r1_losers_only send only Round 1 losers to 2nd Chance (r1_losers_only shows a warning on CGC > Progression that the two-match guarantee is missed); late_entry packs the Round 1 losers into the first 2nd Chance Round 1 matches so a bye team that loses in Main Round 2 takes a reserved 2nd Chance Round 2 place. When no reserved place is free (for example a 24-team group once a fifth bye team loses in Round 2) the advance is held and the match waits for an organiser decision: a 2nd Chance play-in, a non-qualifying guarantee match, or no extra match. Places nobody takes are closed when Main Round 2 is finished, and the opponent gets a walkover. The home team next round is the team that finished its previous match first; a tie, or a team that had a bye, is a random pick and the basis is recorded (match event home_set). New CGC > Progression screen: the "Auto-advance winners" setting (off holds every advance until an organiser approves it), the override drawer (set the winner and method: walkover, forfeit, double forfeit, coin toss, putt-off or admin decision, with a required reason; the audit log keeps before and after; only unplayed later matches are changed and a later match that was already played is flagged), disqualify a team (its unplayed matches end as forfeits and the opponents move on), and the lists of held advances, overflow decisions and flags. New column matches.advance_state (CGC_DB_VERSION 10). Plugin version 0.7.3 (0.7.0 to 0.7.2 were taken by work merged first).
- Review fixes: changing a result by hand never puts a team into a later match that has already been played or finished; that match is flagged on CGC > Progression instead, and a reserved 2nd Chance place counts as free only while its match is unplayed. Changing only how a match ended (same winner) no longer resets the winner's next match; the loser's 2nd Chance place changes only if the new method changes whether the match counts as played. The override drawer now uses only the shared admin design (no styling of its own).

## 0.7.2

- Releases and self-updating. Pushing a version tag (for example v0.7.0) now builds the plugin zip (one folder, cgc-championship, with cgc-championship.php inside) and publishes it as a GitHub Release, using the shared BlueWorx release workflow (.github/workflows/release.yml). The plugin now carries the Plugin Update Checker (v5.7, same as Hiraste) pointed at this repo's Releases, so the CGC site shows "Check for updates" and offers new versions on its own. It loads before the Composer check, so a copy without its vendor folder can still be updated. The folder name cgc-championship is a placeholder until Luke confirms the folder on the CGC site. The release runs Composer (no dev tools) and ships vendor/ through the shared workflow's composer_install option (Foundation pull request 147); the first tag waits until that is merged and v1 is moved. Plugin version 0.7.0.

## 0.7.1

- Demo mode: no real email can leave the site while demo mode is on or cannot be read, including WordPress's own emails (a last check right before sending). Asking for a sign-in link now takes the same time for every email address and does its work after the answer is sent, so the answer can no longer show which addresses belong to players. Version raised on this fix commit, as the card's rule says.

## 0.7.0

- Demo mode can be switched on and off from CGC > Settings, so it no longer needs a change to wp-config.php. It is off by default and only works on a site that allows it (CGC_DEMO_ALLOWED in wp-config.php, or a local or development environment); the live site is never offered the switch. A CGC_DEMO_MODE value in wp-config.php (true or false) still wins and locks the switch with a note. Each change is recorded in the audit log with who made it, and while demo mode is on a banner says: "Demo mode: emails are not sent and the clock can be moved." Review fixes (same version): a failed read of the switch is treated as unknown, not off, so no real email is sent and no change is reported as saved while the database will not answer; an email queued in demo mode stays in the outbox even if demo mode is switched off before it is delivered; a read that fails without an error message is also treated as unknown, an email queued while the switch could not be read stays out of real delivery, a save with no real on or off value changes nothing, a stale answer left by a quietly failed query is never read as the switch, a save whose read-back fails still shows the value that was saved, the Settings route is matched whatever its capital letters, Settings says when it cannot read the switch and disables the switch on a site that blocks demo mode; the Settings screen is now built with the shared BlueWorx page editor (save bar and save messages), with the audited save behind it. Review round 5 (same version): a sign-in link or team invite made in demo mode stays in the outbox even if demo mode is switched off before it is sent; deadline forfeits wait (and the next sweep retries) while the demo switch cannot be read; a failed read of the switch no longer prints a database error into the Settings page. Review round 6 (same version): a sign-in link or invite reads the switch fresh as it is made; the deadline job checks the switch again after it gets the lock, and the sweeper, result auto-confirm and overdue-scorecard checks do nothing while the switch cannot be read (the next sweep retries); a save that loses to another admin no longer prints a database error. Review round 7 (same version): saving the switch takes the same match lock the deadline and result jobs hold, so the switch cannot change in the middle of a job (a save that finds the lock busy changes nothing and says to try again); a sign-in link or invite reads the switch before and after it is made. Review round 8 (same version): a sign-in link or invite is made while holding the match lock, so the switch cannot change while it is made and the email keeps the mode it was made in; a database that refuses named locks can still save the switch (only a lock held by a running job makes the save ask to try again). Plugin version 0.7.0.

## 0.6.1

- M2 payment fixes (two review points left open after M2). (1) A stuck charge whose reference is saved only in the option `cgc_stuck_charge_<payment id>` (the audit row could not be written) now counts as paid on every screen: `PaymentService::holds_money_sql()` also looks for that option, so the Registrations payment column, the team's latest payment, the funnel and the Payments list all agree with each other (the Payments list already showed Paid; the others showed Pending). (2) `checkout()` now also refuses a second charge when a payment of the draft team is marked paid but neither the audit row nor the option could be written (the team update had failed): it uses `team_holds_money()` as well as the stuck-charge check, so a team that has paid is never charged twice. Two end-to-end tests added; the test setups that fake a second request at the same moment now keep the first payment pending until it finishes, as it is in a real race. No table changed. Plugin version 0.6.1.
- Review fixes, round 1 (same version): a paid payment whose refund claim already holds the provider's refund reference no longer counts as holding money (so the captain can pay again after a refund the site could not save); the team's latest payment keeps the provider reference of a stuck charge held only in the option; a second click on a team whose payment is marked paid is told to refresh and check (`cgc_payment_in_progress`) instead of being told the save failed.
- Review fixes, round 2 (same version): a stuck charge the provider has refunded (refund saved only in the refund claim, or an audit row `payment.refund_unsaved`) no longer blocks the captain from paying again (`PaymentService::refund_confirmed_sql()` is now shared by the stuck-charge check and `holds_money_sql()`); the Payments screen shows such a row as "Refunded, not saved yet" with a note, and keeps the Refund button so it can be finished.

## 0.6.0

- M5 Scoring, results and disputes. A captain or second player enters each player's gross score on every hole (the strokes each player gets on each hole are shown); the engine works out the winner and the margin, so nothing is typed. The other team confirms or disputes; silence for 48 hours confirms (timed by CGC Clock, Action Scheduler plus the 15-minute sweeper). A match with no scorecard 48 hours after its date is flagged to the organisers as one that may be forfeited. A dispute goes to the new CGC > Results queue with a 24 hour ruling timer, both scorecards, a message to both teams and "Rule & resolve" (audited). A match level after 18 holes is settled by sudden death holes or a putt-off, stored as method putt_off with its detail. New route POST /wp-json/cgc/v1/wedge/webhook: HMAC-SHA256 over timestamp + "." + raw body, 300-second window, hash_equals, one result per event_id, the result recomputed from the gross scores (a mismatch becomes a dispute; it confirms on its own only when both captains signed off in Wedge). Demo mode adds a "Simulate Wedge result" button that signs a realistic payload and sends it to that route. No table changed (CGC_DB_VERSION stays 9). Plugin version 0.6.0.

## 0.5.0

- M4 Match scheduling and chat. Teams now arrange their matches: each proposes at least 3 dates, 2 on separate weekends (anything else is refused), the home team picks the course, and the other team accepts, counters or declines, with the full proposal history kept. Background jobs (Action Scheduler, group cgc, plus a 15-minute sweeper that catches anything missed, all timed by CGC Clock): round open, escalation 48, 96 and 144 hours after the last proposal or the match opening (reminder, call or text with the phone number, then the admin queue), reminders at 14 days, 72 hours and 24 hours, and the match deadline. At the deadline: a team that engaged wins by walkover, a match nobody engaged in is a double forfeit (the next opponent gets a walkover), and a match both engaged in goes to the organiser for a coin toss, which decides the winner or the date (setting coin_toss_mode, default winner). Also late-cancellation flags (under 24 hours, the organiser decides), suspended matches (resume within 7 days or before the round ends, then replay or coin flip), a lineup that must include the captain or the second player, and match chat (both teams, reserves and admins; flag a message; an admin hides, restores or clears it). New screens: the portal Your matches card, CGC > Matches and CGC > Chat moderation. New table match_events; CGC_DB_VERSION is 9. Plugin version 0.5.0.

## 0.4.4

- Review round 3 fix. Publishing now reads the team ids with a locking read that has no subquery and locks the roster before the team list (whose combined-index subquery is a plain read), so the entry check cannot use a snapshot older than the lock. Plugin version 0.4.4.

## 0.4.3

- Review round 2 fixes. An empty place nobody can still reach (a bye or a played match whose winner left, or a 2nd Chance place whose Main loser never arrives) now counts as forfeited, so the opponent gets a walkover; publishing locks the roster before its first plain read; the earlier finisher is home after a walkover and only an exact tie is random; Update the draw reports a failed read and says when nothing needed changing. Plugin version 0.4.3.

## 0.4.2

- Review round 1 fixes. A swap is refused when the group no longer matches its draw; publishing locks the member and player rows the entry rules read; a failed read while settling a withdrawal is reported, a draft that never held the team is kept, two withdrawn opponents are a double forfeit, and the earlier finisher is home after a walkover; the Draw screen has an Update the draw button for teams that left but are still in unplayed fixtures, and shows who won a walkover; the template setup returns failure (so the upgrade is tried again) when a stage update or the location lookup fails, and reuses a course or venue saved by an earlier try. Plugin version 0.4.2.

## 0.4.1

- Review fixes for M3 (one last round): publishing checks that every team still meets the entry rules and names the teams that do not; the Draw screen sizes its bye warnings from the draw being published and flags a group that changed after the draw; a refund that withdraws a team now removes its draft draw, or gives its opponents walkovers in a published draw (audited); the group builder no longer merges one leftover team into a full group, so a full group stays 64, 32 or 16 (the leftover waits under "Not in a group"); a swap keeps the home sides of an older draw; the template setup renews its claim while it runs; and teams that are in no group can form a new group after a draw is published (CGC > Groups). Plugin version 0.4.1.

## 0.4.0

- M3 Regions, groups and draw engine. The default tournament now has the four stages (group knockout, Regional Final, Group Final, Grand Final), the regions (South West, North West, Midlands, South East with their Regional Final venues, Europe and Rest of World) and the 2026 round date grid moved on to 2027. New CGC > Groups screen builds groups of up to 64 by location and lets an organiser drag teams between groups (each move is audited, with a Move to drop-down as well). New CGC > Draw screen seeds a group (random with a stored seed, combined index or manual), gives byes to seeds 1 to b, previews 63 Main and 31 2nd Chance pre-linked fixtures for a 64-team group, swaps two teams (audited, reason needed), and publishes. A draft draw can be run again; a published one cannot. New code: Domain/Bracket (BracketEngine, SeededRandom), Domain/Championship (ChampionshipTemplate), Infrastructure ChampionshipSetup, GroupService, DrawService and StructureTransaction, Http/DrawAdmin. CGC_DB_VERSION is 8 so existing sites add the template once (no table changed). Review fixes (same version): groups are cut into 64, 32 and 16 first; Rest of World cities with enough teams get their own groups; publishing checks the drawn teams are still entered and that the draft is the one that was checked; the default bye policy publishes only 64, 32 or 16; each group card shows its Regional Final venue; the template is written under a lock; the drag styles now use the design system's own classes. Round 2: the teams are locked while a draw is published, the Publish button is tied to the fixtures on screen, one leftover team gets no group of one, the template lock also works on SQLite and on hosts without named locks, and the venue date shows as stored. Round 3: the Publish button is also tied to the draw seed and bye policy, a pool with exactly one team left over is shared out evenly instead, and the template lock is one claim row with an owner token on every database. Round 4: the Draw screen shows the policy, seed and status from the same read the Publish button checks, a leftover single team joins only the last full group (129 makes 64, 33 and 32), and a setup claim is only taken over after 15 minutes.

## 0.3.0

- Review fixes, round 19 (same version): a stuck charge that is still pending now counts as paid on every screen: `PaymentService::holds_money_sql()` includes a pending payment with a `payment.charge_stuck` audit row, so the Registrations column, the funnel, the portal and the approval check agree with the Payments list. If the audit row cannot be written either, the reference is kept in an option (`cgc_stuck_charge_<payment id>`) so the captain still cannot pay a second time and the organiser can still refund it. Fixed a code-style alignment warning.

- Review fixes, round 18 (same version): a stuck charge (taken by the provider, not saved, not given back) no longer stays hidden when the database is still failing. The Payments list shows it as Paid with its provider reference from the audit row, and Refund first saves it as paid and then refunds it, which also lets the captain pay again.

- Review fixes, round 17 (same version): a charge the site could not save and the provider would not give back now writes the audit row `payment.charge_stuck`, tries once more to mark the payment paid (so it can be refunded from the Payments list), always shows the captain the provider's reference, and stops the captain paying again while it is neither refunded nor saved. Fixed three code-style alignment warnings.

- Review fixes, round 16 (same version): when the provider takes a payment but the site cannot save that it is paid, the charge is given back at once and the captain is told to try again; if the provider will not give it back, the captain is told not to pay again and an audit row `payment.charge_not_saved` keeps the provider's reference for an organiser. The Refund message on the Payments screen now says whether the team was really withdrawn (`PaymentService::refund()` returns `team_withdrawn`).

- Review fixes, round 15 (same version): an organiser can no longer approve a team whose only paid fee the provider refunded but the site could not mark (audit row `payment.refund_unsaved`). Approval checks the team still has a payment that holds money (`PaymentService::team_holds_money()`, using the shared `holds_money_sql()` test) and shows a message saying the fee was refunded.

- Review fixes, round 14 (same version): a payment the provider refunded but the site could not mark refunded no longer counts as paid anywhere: the Registrations payment column shows it as Refunded, the portal gives no ticket for it, the funnel does not count it as paid, and a later real payment is chosen over it. One shared SQL test (`PaymentService::holds_money_sql()`) is used by all of them and by the refund's check for another paid payment. The Payments list still shows the row as Paid so an organiser can use Refund on it to finish saving.

- Review fixes, round 13 (same version): a payment the provider refunded but the site could not mark refunded (audit row `payment.refund_unsaved`) no longer counts as money held, so refunding the team's real fee later still withdraws the team. If that happens when a database failure stopped the team being marked paid, the captain is told to try again. A refund now withdraws any entered team (every status except draft, withdrawn and dq), so later statuses such as active are not left entered. HANDOVER and the code comments no longer say a duplicate refund withdraws the team.

- Review fixes, round 12 (same version): whether a refund withdraws the team is now decided inside the refund's save, after locking the team row, so two refunds of one team's two payments at once leave the team withdrawn when nothing is paid any more. A team is only withdrawn if it is paid or approved, so refunding a payment left behind on a draft team (after a database failure) no longer withdraws it. When the provider refunds an automatic duplicate refund but the site cannot mark it, the provider's reference is kept in the audit log, so Refund on that payment finishes the save without asking the provider again.

- Review fixes, round 11 (same version): refunding a leftover duplicate payment (a team with another payment still paid) no longer withdraws the team or frees its players; the Payments notice says so. The portal ticket and the Registrations payment column now look at the payment that is still paid instead of the newest row, so an automatically refunded duplicate does not hide it. Approving a team, and withdrawing its approval after a profile or handicap change, only change a team that still has the status they read, so a team withdrawn by a refund at the same moment stays withdrawn. If the database fails while marking a team paid, the charge is still given back but the player is told to try again instead of that the team has already paid.

- Review fixes, round 10 (same version): two refunds of one payment started at the same moment can no longer both reach the provider: after a refund claims the payment it reads the payment again and stops if it is no longer paid. A refund claim now carries the time it was made; a recent claim shows "This refund is still going through" (code `cgc_refund_in_progress`) instead of the "result not known" error, which is kept for a claim older than 5 minutes.

- Review fixes, round 9 (same version): when a second payment is taken for a team that has already paid and the provider cannot give it back, the payment is no longer marked Refunded. It stays Paid, an audit row `payment.duplicate_not_refunded` records it, and the player is told an organiser must refund it.


- Review fixes, round 8 (same version): the refund no longer uses a database lock (so it works where `GET_LOCK` is refused and keeps WordPress able to reconnect). Before the provider is asked, the refund is claimed with a plain INSERT on a unique options row (`cgc_refund_claim_<payment id>`), which holds `pending` and then the provider's reference. A claim left behind refuses another provider refund; a claim with a reference is saved again without asking the provider. A failed save counts the reference as kept if the claim holds it, even when the audit row cannot be written.
- Review fixes, round 7 (same version): a refund takes a lock per payment, so two organisers cannot ask the provider twice, and it checks the database can save a refund before any money moves. The provider's reference of an unsaved refund is kept in the audit log and in an option; if neither can be written the organiser is told not to refund again and given the reference.
- Review fixes, round 6 (same version): the invite page only names a guardian when accepting would really set them (they are still on the team and the invitee has none there). A refund saves the payment, the team withdrawal and the audit row in one transaction. If that fails after the provider refunded, nothing is half saved, a `payment.refund_unsaved` audit row keeps the provider's reference, the organiser is told the money was refunded, and Refund again saves it without a second provider refund.

- Review fixes, round 5 (same version): a parent or guardian invited for a player who has left the team before the parent answered is no longer set as that player's guardian when they accept.

- Review fixes, round 4 (same version): a guardian named on an invite is saved only for an invitee under 18 and never replaces a guardian already on the team; the invitee sees the named person before accepting, and the team list shows each under-18's guardian.
- Review fixes, round 3 (same version): a captain can name the parent or guardian already on the team when inviting an under-18, so an under-18 can join a paid or approved team. The database version is now 7.
- Review fixes, round 2 (same version): an under-18 can join a draft team as second player or reserve, and the captain can declare themselves the parent or guardian; a refused profile save no longer cancels a waiting verification; sending new evidence rechecks an approved team; the invite limit per address is counted per captain.
- Review fixes: accepting an invite, removing a player and changing a profile on a paid team now keep the entry rules true, a guardian must be 18 or over, and an approved team goes back to paid when it stops qualifying. Sign-in links are limited to player accounts (no administrators), and team invites are rate limited.
- M2: entry. A player signs up (email and password, or a sign-in link by email), picks a playing location, names a team and pays the £150 entry fee through a demo payment (fake reference, no card, no network). The captain invites a second player and up to two reserves by email or link; invitees accept or decline, and the captain can remove players or cancel invites.
- Entry rules are enforced on the server: minimum age 16 at the tournament start, under-18s need a parent or guardian (18 or over) on the same team, a pro needs an amateur partner, and a player can be on only one team (also guarded by a unique key in the database).
- Player profile: gender, date of birth, pro flag, home club, governing body, WHS ID, handicap index and rounds in the last 12 months, with a live Tier 1 or Tier 2 badge. Players upload a handicap screenshot (JPG, PNG, GIF or WebP, up to 5 MB). Changing handicap details cancels an earlier verification.
- Admin screens (CGC menu): Registrations (registration funnel started, paid, partner invited, partner accepted, handicap verified, approved, grouped; every team; approve a paid team with two verified players), Payments (Paid, Pending and Refunded with the demo label, and Refund (mock) with a required reason that withdraws the team and frees its players), Handicap queue (approve, adjust or reject, each audited) and, in demo mode only, an Email outbox.
- The player portal is a server-rendered block (`cgc/player-portal`) with a page layout, placed on an ordinary page. The database version is now 6 (a home club name column and a guardian marker on team members); the default 2027 tournament and its playing locations are created on install.

## 0.2.3

- Review fixes for M1 (database safety on MySQL/MariaDB): saving a match lineup now takes a lock for that match first, so two overlapping first saves cannot mix lineups, and it stops if the lock or the locked read fails. The lock name includes the database name and table prefix, so two sites on one server never wait for each other.
- A failed "can this table roll back?" check now stops the write instead of allowing it. The plugin asks which database class WordPress really uses (the SQLite drop-in's marker is also defined on MySQL sites), so these checks are never skipped on MySQL. A commit on a new connection (WordPress reconnected mid-save) counts as a failure.
- Upgrades convert any MyISAM plugin table to InnoDB and remove duplicate lineup snapshots (keeping the newest) before the unique key is added. Each delete only works while its audit row exists, and the step stops if the connection changed. The database version is now 5 so existing sites run this once.
- While a match lock or a database transaction is open, WordPress is stopped from quietly reconnecting and re-running a write on a new connection (that write would be saved outside the transaction). The connection is checked when the transaction starts and before and after the commit, and any change counts as a failed save. Each duplicate delete in the upgrade is tied to its own audit row.
- If the lock query itself fails (a dropped connection, or a Galera or Percona cluster that does not allow GET_LOCK), saving a lineup now says the database would not give the lock, keeps the server message for the logs, and writes nothing. It no longer claims the wait is the problem. A real wait that ran out still says another change is in progress.
- A team penalty tie is now decided on the rounded shots each player receives (first listed pays on a tie).

## 0.2.2

- Handover notes brought up to date for M1 (version and test counts). No code change.

## 0.2.1

- Review fixes for M1: overlapping lineup saves wait for each other, saving needs tables that can roll back (new tables are created as InnoDB), course deletion removes tees and holes in one step, a team penalty goes to the player with the most shots, a fake tier no longer skips the minimum rounds, and text such as "d" is refused where a whole number is needed.

## 0.2.0

- M1: the handicap engine. Works out each player's strokes for CGC's method (index cap 28, Tier 1 and 2, plus handicaps reversed) or the WHS four-ball method, from a per-stage handicap profile.
- Stroke allocation by stroke index, a handicap snapshot stored for every player in every match, and Stableford and four-ball matchplay scorers (match state, margin such as 3&2, dormie, extra holes).
- Course, tee and hole data with checks: slope 55 to 155, stroke index 1 to 18 once each, hole pars add up.

## 0.1.6

- Added approved-deps.json so the dependency check passes.
- Index check works on SQLite; reactivation clears the setup-failure notice.
- Browser test setup refuses a non-local site unless its wp-content folder is given, and installs packages in the plugin copy the site loads.

## 0.1.5

- Index checks now compare columns and uniqueness; failed database setup retries every 5 minutes with an admin notice.
- Version check follows WordPress version ordering.
- Lint script no longer needs Composer packages; browser tests install them when missing.

## 0.1.4

- Added a lint script and browser tests that check activation, the database tables and their indexes, and repeat activation.

## 0.1.3

- Database version raised so existing sites recheck their indexes.
- A failed activation no longer switches the plugin off on a site where it was already active.
- The version check treats a prerelease as lower than its release.

## 0.1.2

- Install now checks every custom index, stops activation with a clear error if setup fails, and no longer depends on table-name case.
- The version check now rejects a version that goes down.

## 0.1.1

- Added the standard BlueWorx WordPress CI workflow (needs Luke to add it) and a Vercel config so Vercel no longer builds this repo.
- Added the assets/src/index.js entry file so the front-end build runs.

## 0.1.0

- New plugin scaffold: Composer (Action Scheduler, Faker), `@wordpress/scripts`, PSR-4 `CGC\Championship\`.
- Activation and upgrade routine creates all 32 `cgc_*` tables with `dbDelta`. Safe to run again.
- Roles and capabilities: super admin, tournament admin, group manager, player.
- Clock (demo-aware), Settings, audit logger and the `CGC_DEMO_MODE` switch.
- PHPCS, PHPStan, PHPUnit and a pre-commit check that blocks a commit without a version bump.
- `HANDOVER.md` skeleton.
