# Route planning components

Logical home for the journey-finding code. The implementation files currently live one level up in `src/` so the existing autoloader and cPanel loader file list continue to work without a breaking change. This directory documents the grouping and points to the authoritative design notes.

## Components

| File (in `src/`) | Role |
|------------------|------|
| `Transit.php` | Timetable search: nearby stops, direct services, connection scan (forward / arrive-by), label propagation, transfer rules. |
| `StreetJourneys.php` | Orchestration: multi-round walking verification, refinement, final ranking, budgets. |
| `WalkingRouter.php` | FOSSGIS OSRM foot client, public-stop cache, pacing, response validation. |
| `WalkingAccess.php` | Resolution of personal endpoints against mapped access points. |
| `WalkingRouteException.php` | Structured walking failures (no_segment, no_route, etc.). |
| `TransferRules.php` | Official minimum connection times and transfer constraints. |
| `TransferGuide.php` | Station-level transfer guidance for the UI. |
| `RouteTrace.php` | Streaming NDJSON events used by the Route Logic visualizer. |

## Design document

Read **[docs/route-planning.md](../../docs/route-planning.md)** before changing any of these files. It records the constraints (cPanel / shared hosting, real pedestrian routing, verifiable results, streaming trace) and the reasons for the current algorithm and budgets.

## Future move

A later change can move these files into this directory under the `App\Planning` namespace and update the autoloader + references. Until then, treat this README as the logical map.
