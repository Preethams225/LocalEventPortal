LOCAL EVENT & CLUB MANAGEMENT PORTAL
====================================
Comprehensive Multi-Club Event Discovery, Club Head Portals, QR Ticketing,
Admin Approvals, Follower Notifications & Helpdesk Messaging System.

REQUIREMENTS
------------
- XAMPP / WAMP / MAMP or PHP 8.0+ CLI.
- PDO SQLite extension enabled.

HOW TO RUN
----------
Option 1: Using XAMPP / Apache
1. Copy the `LocalEventPortal` folder into your web root (e.g. `C:\xampp\htdocs\LocalEventPortal`).
2. Start Apache in the XAMPP Control Panel.
3. Open your browser and visit:
   http://localhost/LocalEventPortal/
4. The SQLite database `event_portal.sqlite` is automatically generated and seeded on first run!

Option 2: Using Built-in PHP CLI Server
1. Open PowerShell or Command Prompt in this folder.
2. Run:
   php -S localhost:8000
3. Open your browser and visit:
   http://localhost:8000/

DEMO ACCOUNTS (ROLE & CLUB HIERARCHY)
--------------------------------------
1. Campus Administrator:
   - Email: admin@localportal.test
   - Password: admin123
   - Capabilities:
     * Review & Approve/Reject pending event requests submitted by Club Heads.
     * Register new Clubs and generate login credentials for designated Club Heads.
     * Full user directory & role management.
     * Direct helpdesk communication with Club Heads.

2. Dedicated Club Heads (Each Club Has Its Own Organizer Workspace):
   - Tech Innovators Club Head:
     * Email: techhead@localportal.test / Password: tech123
   - Creative Photography Guild Head:
     * Email: photohead@localportal.test / Password: photo123
   - Apex Sports Club Head:
     * Email: sportshead@localportal.test / Password: sports123
   - Cultural Arts Society Head:
     * Email: artshead@localportal.test / Password: arts123
   - Capabilities:
     * Dedicated Club Workspace branded to their assigned chapter.
     * Submit new events (automatically routed as "Pending Admin Approval").
     * Manage club showcase photo gallery.
     * Update club founding history, achievements, and milestones.
     * Answer student Q&A inquiries on events and reply to club messages.
     * Gate QR Check-in desk and CSV attendee roster exports.

3. Student / Attendee:
   - Email: student@localportal.test
   - Password: student123
   - Capabilities:
     * Browse approved events with live filters (Category, Keyword, Free/Paid).
     * Follow favourite clubs and receive instant notifications when they host events!
     * Ask questions on specific events via the Event Q&A Inquiry box.
     * Send direct messages to Club Heads.
     * Register for events (simulated UPI/Card payment) and get scannable QR ticket passes.
     * Submit 5-star ratings and reviews.

FEATURES & MODULES
------------------
- Event Discovery & Live Search Filters (index.php)
- Club Chapters, Histories & Photo Showcase (club.php)
- Club Follower System & Notification Bell (notifications.php)
- Event Inquiries & Direct Messaging (messages.php)
- Offline Scannable QR Code Ticketing (ticket.php)
- Gate Check-in Desk & Live Token Verification (checkin.php)
- Attendee Roster CSV Export (export_attendees.php)
- Admin Approval Queue & Club Head Provisioning (dashboard.php)
