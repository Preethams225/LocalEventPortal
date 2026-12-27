# ✦ LocalEvent — Campus & Community Event Portal

A full-stack **Campus Event Discovery, Multi-Club Workspace, College ID Verification, Razorpay Checkout & QR Check-In Portal** built using **PHP 8+, MySQL 8 / SQLite 3 (PDO), JavaScript, and Progressive Web App (PWA) technologies**.

LocalEvent is designed to simplify campus event management by connecting students, club heads, and campus administrators through a centralized event management platform.

---

## 📌 Project Information

| Category | Details |
|---|---|
| Project Name | LocalEvent – Campus & Community Event Portal |
| Project Type | Full-Stack Web Application |
| Frontend | HTML5, CSS3, JavaScript |
| Backend | PHP 8+ |
| Database | MySQL 8 / SQLite 3 |
| Database Connectivity | PDO |
| Payment Gateway | Razorpay |
| AI Integration | Google Gemini API |
| Maps | OpenStreetMap + Leaflet |
| Charts | Chart.js |
| QR Technology | Browser-based QR Scanner |
| Application Type | Progressive Web Application (PWA) |
| Version Control | Git & GitHub |

---

## 🌟 Key Features

| Module | Capabilities |
|---|---|
| **Student Identity Verification** | Six-digit email OTP verification, college ID card upload, admin approval, and automated welcome emails. |
| **Multi-Club Workspaces** | Individual dashboards for club heads with custom logos, banners, and student rosters. |
| **Event Management** | Event creation, approval, rejection, venue conflict detection, and event lifecycle management. |
| **Event Discovery & Maps** | Event browsing, filtering, OpenStreetMap integration, Leaflet GPS pins, and calendar export. |
| **Waitlist Management** | Automatic waitlist promotion when event tickets become available. |
| **Online Payments** | Razorpay order creation, server-side payment signature verification, and webhook validation. |
| **QR Ticketing** | QR-based event tickets and browser webcam scanning. |
| **Attendance Management** | Duplicate scan prevention and attendance tracking. |
| **E-Certificates** | Attendance-based certificate generation and verification. |
| **Analytics Dashboard** | Participation statistics, payment charts, and CSV report exports. |
| **Campus AI Assistant** | Google Gemini API integration with local database fallback. |
| **Progressive Web App** | PWA support, web manifest, and service worker functionality. |

---

## 🏗️ System Architecture

The application follows a three-tier architecture.

### 1. Presentation Layer
- HTML5
- CSS3
- JavaScript
- Responsive user interface
- Progressive Web App components

### 2. Application Layer
- PHP 8+
- Authentication and authorization
- Event management logic
- Payment processing
- QR ticket validation
- Email OTP verification
- AI assistant integration

### 3. Data Layer
- MySQL 8
- SQLite 3
- PDO database connectivity
- Relational database operations

### Application Workflow

```text
Students / Club Heads / Admin
             |
             v
     Presentation Layer
      HTML / CSS / JS
             |
             v
      Application Layer
           PHP 8+
             |
       +-----+------+
       |     |      |
       v     v      v
    MySQL  SQLite External APIs
                   |
          +--------+--------+
          |        |        |
          v        v        v
       Razorpay  Gemini  OpenStreetMap
```

---

## 📸 Application Screenshots

### 1. Home Page
![Home Page](presentation/slides_assets/shot_01_hero.png)

### 2. Event Discovery
![Event Discovery](presentation/slides_assets/shot_03_events_filter.png)

### 3. Event Registration
![Event Registration](presentation/slides_assets/shot_04_register_modal.png)

### 4. Event Map
![Event Map](presentation/slides_assets/shot_05_event_map.png)

### 5. Organizer Dashboard
![Organizer Dashboard](presentation/slides_assets/shot_06_organizer_dashboard.png)

### 6. Admin Approvals
![Admin Approvals](presentation/slides_assets/shot_07_admin_approvals.png)

### 7. Analytics Dashboard
![Analytics Dashboard](presentation/slides_assets/shot_08_analytics_charts.png)

### 8. QR Check-In
![QR Check-In](presentation/slides_assets/shot_09_checkin_desk.png)

### 9. QR Ticket
![QR Ticket](presentation/slides_assets/shot_10_qr_ticket.png)

---

## 💻 Local Development Setup

### Prerequisites

Install the following software:

- PHP 8.0 or above
- MySQL 8.0 (if using MySQL)
- XAMPP (optional)
- Git
- Modern web browser

### Option A: Using PHP Built-in Server (SQLite)

**Step 1:** Clone the repository.

```bash
git clone https://github.com/Preethams225/LocalEventPortal.git
```

**Step 2:** Navigate into the project directory.

```bash
cd LocalEventPortal
```

**Step 3:** Configure environment variables.

Copy `.env.example` to `.env` and configure the required settings.

**Step 4:** Start the PHP development server.

```bash
php -S localhost:8000
```

**Step 5:** Open the application.

```text
http://localhost:8000/
```

### Option B: Using XAMPP (Apache + MySQL)

**Step 1:** Install and open XAMPP.

**Step 2:** Start Apache and MySQL.

**Step 3:** Create a database named:

```text
localevent
```

**Step 4:** Copy the project folder into:

```text
C:\xampp\htdocs\LocalEventPortal
```

**Step 5:** Configure the `.env` file.

```env
DB_DRIVER=mysql
DB_HOST=localhost
DB_NAME=localevent
DB_USER=root
DB_PASS=
```

Add the other required API and email configuration values using `.env.example`.

**Step 6:** Open the application.

```text
http://localhost/LocalEventPortal/
```

---

## 🚀 Deployment Guide

The application can be deployed using a PHP-compatible hosting platform that supports MySQL.

### Recommended Hosting: Railway

The repository includes a Dockerfile intended for container-based deployment.

General deployment workflow:

1. Create an account on Railway.
2. Create a new project.
3. Select Deploy from GitHub Repository.
4. Connect the `LocalEventPortal` repository.
5. Configure the application service.
6. Add a MySQL database service.
7. Configure the required environment variables.
8. Configure persistent storage for uploaded files.
9. Generate a public application domain.
10. Test the deployed application.

### Required Environment Variables

Refer to `.env.example` for the complete configuration.

Typical variables include:

```env
APP_BASE_URL=

DB_DRIVER=mysql
DB_HOST=
DB_NAME=
DB_USER=
DB_PASS=

RAZORPAY_KEY_ID=
RAZORPAY_KEY_SECRET=

GEMINI_API_KEY=
```

Configure email SMTP variables if email verification and password reset features require them.

**Important:**
- Never upload your actual `.env` file.
- Never expose payment gateway secrets or API keys.
- Configure database credentials through your hosting provider.
- Use persistent storage for user-uploaded files.
- Configure Razorpay webhooks using the deployed application URL.

**Deployment status:** Deployment instructions are provided; a working public deployment URL will be added after successful hosting and testing.

---

## 🔐 Security Features

- Email OTP-based student verification.
- College ID verification by administrators.
- Role-based access control.
- Server-side payment verification.
- Razorpay webhook signature validation.
- Duplicate QR scan prevention.
- Environment-based configuration for sensitive credentials.
- Database access through PDO.
- Password reset functionality.

---

## 📂 Project Structure

```text
LocalEventPortal/
│
├── assets/
│   ├── icons/
│   ├── images/
│   ├── js/
│   └── style.css
│
├── includes/
│   ├── auth.php
│   ├── db.php
│   ├── footer.php
│   ├── functions.php
│   └── header.php
│
├── presentation/
│   ├── slides_assets/
│   └── interactive_demo_deck.html
│
├── uploads/
│
├── index.php
├── dashboard.php
├── analytics.php
├── calendar_ics.php
├── certificate.php
├── chatbot.php
├── checkin.php
├── club.php
├── event.php
├── export_attendees.php
├── export_report.php
├── forgot_password.php
├── invitations.php
├── messages.php
├── notifications.php
├── profile.php
├── razorpay_api.php
├── razorpay_webhook.php
├── reset_password.php
├── ticket.php
├── verify_email_otp.php
│
├── .env.example
├── .gitignore
├── .htaccess
├── Dockerfile
├── manifest.json
├── sw.js
└── README.md
```

---

## 🔧 Technologies Used

| Technology | Purpose |
|---|---|
| PHP 8+ | Backend development |
| MySQL 8 | Relational database |
| SQLite 3 | Lightweight database |
| HTML5 | Web page structure |
| CSS3 | Styling and responsive design |
| JavaScript | Client-side functionality |
| PDO | Database connectivity |
| Razorpay | Online payment processing |
| Google Gemini API | AI assistant |
| Leaflet | Interactive maps |
| OpenStreetMap | Map data |
| Chart.js | Analytics visualization |
| QR Code Scanner | Event check-in |
| Git | Version control |
| GitHub | Source code hosting |
| Docker | Containerization |

---

## 🔗 Project Links

**GitHub Repository:**

https://github.com/Preethams225/LocalEventPortal

**Live Demo:** Coming soon.

---

## 🔮 Future Enhancements

- Mobile application using Flutter.
- Push notifications for upcoming campus events.
- Advanced event recommendation system.
- Improved admin analytics.
- Multi-college event collaboration.
- Enhanced reporting and attendance insights.
- Additional payment and authentication options.

---

## 👨‍💻 Development

Developed as a campus event management project to simplify event discovery, registration, club coordination, payment processing, and attendance tracking.

**Project:** LocalEvent – Campus & Community Event Portal

**Repository:** Preethams225/LocalEventPortal

---

## 📄 License

This project is intended for educational and demonstration purposes.

Add an appropriate open-source license before permitting external reuse or redistribution.
