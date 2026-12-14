# Route planning — design and choices

This document explains how Nextstop finds journeys. It is written for both humans and LLM agents so that future changes stay consistent with the original constraints and trade-offs.

## Goals and constraints

- Must run on a standard cPanel / shared-hosting environment (PHP 8.1+, SQLite, no long-running workers, limited CPU/memory).
- Timetable data lives in `var/transit.sqlite` (imported GTFS).
- Walking must use real mapped pedestrian paths (FOSSGIS OSRM foot), never straight-line estimates labelled as street routes.
- Results must be verifiable: a journey is only returned after its walking legs have been checked against the router (or explicitly marked as limited).
- Streaming progress (`trace:1`) is a first-class feature so the Route Logic visualizer can show every step.
- Prefer fewer, high-quality journeys over a large Pareto set.

## High-level flow

1. **Nearby stop discovery** (`Transit::nearby`)  
   Bounding-box + distance, limited to the closest usable stops (normally ≤ 6–30). Endpoint-aware (pickup/drop-off).

2. **Direct services**  
   SQL on `stop_times` looking for a single trip that serves both a start-side and destination-side stop.

3. **Connection scan** (`Transit::scan` / `scanArrivingBy`)  
   Forward (earliest arrival) or reverse (arrive-by) scan over the materialized `connections` table.  
   Label propagation with dominance. Limited walking transfers between nearby stops.

4. **Candidate generation**  
   Top candidates (usually 1–2) are extracted.

5. **Walking verification & refinement** (`StreetJourneys::plan`)  
   Up to 3 rounds. Each round:
   - Calls the timetable planner with the current set of verified walk durations.
   - Verifies required walk legs via `WalkingRouter` (external OSRM, paced, budgeted).
   - Rejects journeys that miss boardings/transfers once real walk times are known.
   - May widen the stop set or re-scan with corrected times.

6. **Final selection**  
   Verified journeys are ranked (arrival time, then walk-to-board). At most two are returned.

## Key design choices (and why)

| Choice | Reason |
|--------|--------|
| Custom connection-scan style algorithm instead of RAPTOR/OTP | Fits inside PHP + SQLite on shared hosting; full control over the streaming trace; no external service dependency for the timetable search. |
| Estimated walks first, verified walks later | Avoids calling the external router for every possible transfer during the scan. |
| Multi-round refinement | Corrects the timetable search once real walk times are known so missed boardings are not offered. |
| Strict budgets (max 8 lookups, 45 s total, 24 s routing, 1 req/s pacing) | Protects the shared host and the public OSRM service. |
| Public stop-to-stop walks cached 30 days; personal endpoints request-local only | Privacy: GPS/address coordinates are never persisted. |
| Transfer rules applied during the scan | Official minimum connection times are enforced before a journey is offered. |
| Mode filters (`bus`/`train`/`ferry`) applied inside the scan | Excluding a mode changes which connections are considered, not just post-filtered. |
| Streaming NDJSON trace | Powers the Route Logic visualizer and makes the search observable. |

## Files (current locations)

- `src/Transit.php` — timetable search, nearby stops, direct + connection scan, label propagation.
- `src/StreetJourneys.php` — orchestration, walking verification, refinement rounds, final ranking.
- `src/WalkingRouter.php` — OSRM client, caching rules, pacing, response validation.
- `src/WalkingAccess.php` — access-point resolution for personal endpoints.
- `src/TransferRules.php` — official transfer constraints.
- `src/TransferGuide.php` — station transfer guidance.
- `src/RouteTrace.php` — streaming events consumed by the visualizer.
- `api.php` (`action=plan`) — HTTP entry point that calls `StreetJourneys::plan`.

## Known limitations (current)

- Walking verification is the dominant latency source (external HTTP + pacing).
- Refinement can re-run the full connection scan.
- No GTFS-Realtime (timetable estimates only).
- Limited multi-criteria diversity (primarily optimizes arrival time).
- Accessibility / step-free routing is not guaranteed.

## Future speed work (cPanel-compatible)

Highest-leverage changes that stay inside the existing constraints:
1. Verify walking only on the final 1–2 candidates (avoid most OSRM calls and most re-scans).
2. Precompute a modest stop-to-stop walking matrix at import time.
3. Optional DigitalOcean Function that serves the walking matrix or proxies OSRM without the shared-host rate limit.

See also: `docs/walking.md`, `docs/search-options.md`, `docs/arrival-planning.md`.
