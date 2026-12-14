# Nextstop — Perth in motion

**Release rule:** checked commit → GitHub main with passing CI → existing passkey updater → matching live file hashes. See [AGENTS.md](AGENTS.md), [release instructions](docs/releases.md) and [route planning design](docs/route-planning.md).

A clean, mobile-friendly Perth public transport map built with PHP, Leaflet and OpenStreetMap. Your selected bus/train has a bright **YOUR NEXT BUS / TRAIN** marker. Other vehicles on the same line stay visible, so you can see the service behind it. Unrelated bus lines disappear when you select a journey; train and ferry lines remain visible; a switch brings back the network.

## What works

- **Settings** beside the map zoom controls saves device preferences for Perth places, public phones, WC pins, shower services, nearby services and automatic transfer guidance. Turn on **Only show toilets currently listed as open** to hide WC pins with unknown hours. Unchecking a layer in Settings removes its shortcut and pins. A shortcut brings a matching pin into view and shows a temporary message if the search finds none. Tap again with a pin in view to pause the layer. The transport shortcut hides vehicle, stop and countdown markers while keeping route lines visible. A first-party preference cookie remembers settings, paused layers and search mode choices between visits. Journey aids include an expiring pilot of selected Transperth stop notices, Perth Busport and free-bus tips, and a later departure check for the selected route and stop pair on its GTFS service day.

- Phone search toggles for Bus, Train, Ferry, Uber and Walk. Transport choices constrain the actual route search; Walk off removes walking-only suggestions over ten minutes while retaining access and transfer walks. [Search options](docs/search-options.md).
- Failed endpoint searches can show an OpenStreetMap polygon and suggested walking GPS point, with a button to re-search there. Short access-only walks no longer produce a false walking-service outage. [Walking access](docs/walking-access.md).

- The latest trip search resumes on this device after closing the page, with the same places and map view and freshly checked departures. Clear cancels it. Map-only mode lists every found nearby direction and draws the matching route shapes. See [saved trips](docs/saved-trips.md).

- **Arrive by** in the main phone trip form plans backwards from when you need to be at the destination. Native Perth date/time pickers and quick arrival shortcuts lead to a clear **Leave by** result, including checked walking and transfers. Impossible or past arrival deadlines are explained. See [arrival planning](docs/arrival-planning.md).
- **Route logic** (`routelogic.php`, linked under About) streams the existing Leave now search as you pick two points. The map follows the current step and highlights the chosen journey. The timeline keeps all stop shortlists, timetable scans and walking checks, with exact positions on inspection and separate views for walking attempts and all paths. Design and constraints are documented in [route planning](docs/route-planning.md).

- Optional **Open in Uber** card for the actively followed real journey when its final walk exceeds three minutes. Shows a rough AUD range and walking minutes avoided; the official Uber app/mobile website confirms pickup, fare and booking. See [last-mile settings](docs/last-mile-uber.md).
