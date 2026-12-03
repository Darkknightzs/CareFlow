# CareFlow — Smart Hospital OPD Queue & Appointment Management System

CareFlow is a web-based Hospital OPD Queue & Appointment Management System built with PHP 8.2, MySQL/TiDB, and Tailwind CSS. It replaces physical waiting-room chaos with real-time token tracking, dynamic wait-time estimation, and role-based clinical workflows.

## Key Features
- **Patient Self-Booking (`book_appointment.php`)**: Slot-aware online appointment booking (morning & evening OPD shifts) with capacity enforcement and DB-level double-booking protection (`UNIQUE (doctor_id, scheduled_time)`).
- **Live Token Lookup (`lookup.php`)**: Patients can check their live queue position and estimated wait time using their mobile number or booking reference.
- **Reception & Check-in Desk (`checkin.php`)**: Walk-in registration, pre-booked patient check-in, and automatic sequential token generation.
- **Doctor Consultation Cabin (`dashboard.php`)**: One-click patient promotion, consultation completion, no-show/cancel handling, and real-time service time tracking.
- **Live Waiting Lounge Billboard (`display.php`)**: Auto-refreshing TV/kiosk display showing active tokens and up-next queues across all OPD departments.
- **Hospital Administration (`admin.php` & `export.php`)**: Central monitoring, CSV export, and an admin-only Demo Simulation Studio (`dark`) for time-anchored dataset seeding.

## Tech Stack
- **Backend**: PHP 8.2 (PDO MySQL with Prepared Statements, bcrypt password hashing, session fixation protection)
- **Database**: MySQL 8.0 / TiDB Cloud (SSL-enabled)
- **Frontend**: Tailwind CSS, Phosphor Icons, AJAX live polling
- **Deployment**: Local (`setup.bat` / `start.bat`) or Docker (`Dockerfile` + `render.yaml`)

## Quick Start (Windows Local)
1. Ensure **XAMPP (MySQL)** or **MySQL 8.0** is installed and running.
2. Run `setup.bat` — initializes `hospital_queue`, imports `database/schema.sql`, seeds the 45-patient dataset, and starts the server at `http://localhost:8000/login.php`.
3. For subsequent runs, double-click `start.bat`.

## Security Notes
- All SQL queries with user input use PDO prepared statements.
- Passwords are stored using `PASSWORD_DEFAULT` (bcrypt) and verified with `password_verify()`.
- `session_regenerate_id(true)` is enforced on login to prevent session fixation.
- Optional demo credential fallback is gated behind `DEMO_MODE=true` (disabled by default).
