# ✦ LocalEvent — Campus & Community Event Portal

A full-stack **Campus Event Discovery, Multi-Club Workspace, College ID Verification, Razorpay Checkout & QR Check-In Portal** built with **PHP 8+**, **MySQL 8 / SQLite 3 (PDO)**, and **PWA** support.

---

## 🌟 Key Features

| Module | Capabilities |
| :--- | :--- |
| **Student Identity Gate** | 6-digit Email OTP verification + College ID card upload reviewed & approved by Campus Admin with automated welcome email. |
| **Multi-Club Workspaces** | Each Club Head gets an isolated dashboard (`created_by`) with custom logo, dashboard banner, and student rosters. |
| **Event Lifecycle & Map** | Pending $\rightarrow$ Approved / Rejected workflow, venue conflict detection, OpenStreetMap + Leaflet GPS pins, `.ics` calendar export & sold-out waitlist auto-promotion. |
| **Razorpay Live Checkout** | Server-side Razorpay Order creation + HMAC-SHA256 signature & webhook verification prior to issuing QR passes. |
| **Gate QR Check-In & Certs** | Browser webcam QR scanner (`checkin.php`) with duplicate-scan prevention and attendance-gated verifiable E-Certificates. |
| **Analytics & Campus AI** | Chart.js participation/fee charts (`analytics.php`), CSV exports, and Google Gemini AI assistant with local DB fallback. |

---

## 🚀 Deploy Live (GitHub + Railway / Render)

> **Note:** GitHub Pages only hosts static HTML/CSS/JS and cannot run PHP or databases. Push this repository to GitHub, then connect it to **Railway** or **Render** (Docker) to generate your public `https://...` URL.

### Recommended: Railway (PHP 8.2 + MySQL 8)
1. Push this repository to GitHub.
2. Create a **New Project $\rightarrow$ Deploy from GitHub repo** on Railway (it auto-detects `Dockerfile`).
3. Click **+ New $\rightarrow$ Database $\rightarrow$ MySQL** in the same Railway project (`MYSQL_URL` is auto-injected; `includes/db.php` connects & creates all 18 InnoDB tables + indexes automatically).
4. *(Recommended)* Attach a **Volume** mounted at `/var/www/html/uploads` so uploaded College IDs and banners persist across redeploys.
5. Add environment variables from `.env.example` (`RAZORPAY_KEY_ID`, `RAZORPAY_KEY_SECRET`, `GEMINI_API_KEY`, `APP_BASE_URL`) and click **Generate Domain** under Service Settings $\rightarrow$ Networking.

---

## 💻 Local Development Setup

### Option A: Built-in PHP Server (SQLite default)
```bash
php -S localhost:8000
```
Open: `http://localhost:8000/`

### Option B: XAMPP (Apache + MySQL)
1. Start **Apache** and **MySQL** in XAMPP Control Panel and create database `localevent`.
2. Copy `.env.example` to `.env`, set `DB_DRIVER=mysql`, `DB_NAME=localevent`, `DB_USER=root`, `DB_PASS=`.
3. Open `http://localhost/LocalEventPortal/`

---

## 🔑 Default Demo Credentials

| Role | Authority | Email | Password |
| :--- | :--- | :--- | :--- |
| **Admin** | Campus System Center | `admin@localportal.test` | `admin123` |
| **Club Head** | Tech Innovators Club | `techhead@localportal.test` | `tech123` |
| **Club Head** | Creative Photography Guild | `photohead@localportal.test` | `photo123` |
| **Club Head** | Apex Sports & Fitness | `sportshead@localportal.test` | `sports123` |
| **Club Head** | Cultural & Performing Arts | `artshead@localportal.test` | `arts123` |
