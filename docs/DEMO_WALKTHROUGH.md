# Demo walkthrough (20 minutes)

For the person showing the season to Seb. It follows the 11 moments of `docs/BUILD_BRIEF.md` section 1. Set up once, before the meeting:

```
wp cgc reset --yes
wp cgc seed --season=2027 --seed=42
wp cgc snapshot build-presets      # plays the whole season once and saves a snapshot at every preset (about 40 minutes)
```

Without WP-CLI: `php tests/integration/demo-run.php <path-to-wordpress> reset seed:42` and then the `sim:` and `snapshot:` steps (see HANDOVER.md). With the snapshots in place, every jump below takes about 30 seconds. Without them a jump plays the season on from where it is and can take minutes.

Open **CGC > Demo console**. The date slider and the ten presets are at the top. "Viewing as" at the top of every screen switches between Super Admin, Tournament Admin, Player and the public site.

| Min | Moment | Preset | What to open and say |
|---|---|---|---|
| 0–2 | Start | Entries open (15 Jan) | **Overview**: about 600 teams in 12 groups. **Entrants and teams**: the registration funnel, with paid, pending and refunded payments ("Paid (demo)", fake references `demo_pi_...`). **Handicap queue**: a few checks waiting. |
| 2–4 | 1 Entry | Entries open | Switch to **Player**: sign up and entry screens, pay £150 (demo), invite a partner, upload handicap proof. The new team shows in the admin funnel. |
| 4–6 | 2 Golden Ticket draw | Golden Ticket draw (9 Apr) | **Finals > Golden Tickets**: four tickets, the stored random seed, the winners' Regional Finals. An unanswered ticket expires and passes to the next team in the drawn order. **Email outbox**: the winners were told. |
| 6–8 | 3 Groups and 4 Draw | Draw published (26 Apr) | **Groups**: sizes, regions and the Regional Final venue of each region; moving a team writes an audit row. **Draw**: seeds 1 v 64, 32 v 33. Show SW-2 to see Jordan & Riley's first-round bye, which the organiser gave them with an audited swap. SW-2 has 60 teams and the late-entry policy, so four seeds have a bye and a bye team that loses round 2 takes a reserved 2nd Chance place; UAE (24 teams) shows the byes and the overflow banner. |
| 8–10 | 5 Self-scheduling | Main R1 mid-way (8 May) | **Matches**: "Needs a decision" lists the matches where a team stopped answering, after reminders at 48 hours. Below it, agreed dates and open proposals. Deadlocks go to a coin toss: three are tossed by July. The next preset shows a player proposing dates. |
| 10–12 | 6 Scoring and 7 Confirmation | Main R1 mid-way | It is Saturday noon, so about 90 matches are waiting for a score. **Results**, at the bottom: pick a match and press "Simulate Wedge result". It is worked out from the holes and confirmed. Pick another and press "Simulate a Wedge result with a wrong margin": it goes to the **Dispute queue** at the top. Rule on it with a reason. |
| 12–14 | 8 Main and 2nd Chance | R1 closed, 2nd Chance populated (25 May) | **Progression**: winners advanced, first-played-match losers dropped into 2nd Chance, which runs one round behind. Override a result and see the cascade. Round two has just opened, so go to **Demo console > Sign in as Jordan** and open their next match: propose three dates, two of them on separate weekends, and send a chat message. Use the sign-in bar to go back to Super Admin. |
| 14–16 | Mid-season | Main R3 mid-way, then R6 and 2nd Chance R5 closing (25 Sep) | **Overview** progress per group: forfeits and walkovers have happened by themselves at deadlines. |
| 16–18 | 9 Group Finals and Regional Finals | Rest of World Group Finals, then Regional Finals week | **Finals**: Rest of World groups play a seventh match, the Main team at home. UK and Europe qualifiers (Main winner, 2nd Chance winner, Golden Tickets) go to their region's venue. The 2nd Chance +1 shot penalty shows in the handicaps and only here. |
| 18–19 | 10 Grand Final | Grand Final | **Finals > Grand Final**: three rounds at Vilamoura, one leaderboard, the penalty gone. |
| 19–20 | Storyline | Any | **Demo console > Jordan & Riley**: a first-round bye, a loss in round two, 2nd Chance won, the Regionals penalty, qualified for Vilamoura. "Sign in as Jordan" shows it from the player's side: team, matches, route status, notifications. |

## Going back in time

The slider and presets also go backwards: the console restores the nearest earlier snapshot and plays forward from it. Before the meeting, check that a snapshot exists for each preset (Demo console > Saved moments).

## If something looks wrong

* A jump says "There is no snapshot from before that date": run Reset, seed again and build the snapshots, or restore the nearest one by hand.
* Numbers differ from the last rehearsal: the same seed always gives the same season, so the seed, the version of the plugin or a setting changed. `wp cgc seed --seed=42` on a clean database gives the rehearsal's season again.
* Emails are never sent in demo mode. They are in **Email outbox**.
