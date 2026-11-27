# 🍽️ ARISE — Smart Dining System (SDS)

[![PHP Version](https://img.shields.io/badge/PHP-8.2%2B-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/)
[![MySQL](https://img.shields.io/badge/MySQL-Database-4479A1?style=for-the-badge&logo=mysql&logoColor=white)](https://www.mysql.com/)
[![TailwindCSS](https://img.shields.io/badge/TailwindCSS-Styling-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white)](https://tailwindcss.com/)
[![Chart.js](https://img.shields.io/badge/Chart.js-Analytics-FF6384?style=for-the-badge&logo=chartdotjs&logoColor=white)](https://www.chartjs.org/)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg?style=for-the-badge)](LICENSE)

> **ARISE Smart Dining System (SDS)** is a full-featured, modern restaurant web application built with PHP, MySQL, TailwindCSS, and JavaScript. It streamlines dining room ordering with a widescreen customer portal, real-time kitchen chef management, instant UPI QR payments, and advanced food waste analytics.

---

## 📸 Widescreen Desktop Interface Gallery

![Main Ordering Portal](ui-previews/02_main_ordering_cart.png)

| Desktop Table Selection | Widescreen Menu Portal |
|---|---|
| ![Table Selection](ui-previews/01_table_selection.png) | ![Browse Menu](ui-previews/03_browse_menu_modal.png) |

| Instant UPI QR Payment | Live Order Tracking |
|---|---|
| ![Payment Modal](ui-previews/04_payment_modal.png) | ![Order Tracking](ui-previews/05_active_order_tracking.png) |

| Kitchen Chef Dashboard | Food Waste Analytics |
|---|---|
| ![Chef Dashboard](ui-previews/06_chef_dashboard.png) | ![Waste Analytics](ui-previews/06_chef_dashboard.png) |

---

## ✨ Key Features & Modules

### 📱 1. Customer Ordering Portal (`index.php`)
- 🪑 **Interactive Table Picker**: Choose dining table (1–10) with dark glassmorphic tiles.
- 🖥️ **Widescreen Desktop Layout**: 2-Column web interface with a responsive dish menu grid on the left and sticky table bill summary on the right.
- 🔍 **Live Search & Category Filter Tabs**: Instantly filter dishes by name or category (*Starters*, *Main Course*, *Breads*, *Desserts*).
- ➕ **Portion Quantity Controls**: Adjust portion count per item (+/−) before adding to table order.
- 📲 **Instant UPI QR Payments**: Auto-generates scannable UPI QR code (`upi://pay`) for GPay, PhonePe, and Paytm. Supports Cash & Card options.
- ⏱️ **Live Order Progress Timeline**: Real-time 5-second AJAX polling status (*Placed → Preparing → Ready to Serve*).

### 👨‍🍳 2. Kitchen Chef Dashboard (`chef.php`)
- 📋 **Active Orders Kanban Grid**: Table-grouped live orders with itemized item breakdown and order age timer (*e.g., "3 min ago"*).
- ⚡ **One-Click Ready Updates**: Mark single items or entire orders as *Ready* with instant notification sync to customer view.
- 🍲 **Inventory & Menu Control**: Add new menu items with image paths, edit stock quantities, toggle availability (*Ready / Not Ready*), or delete items.
- 📈 **KPI Metrics Row**: Track active orders count, pending kitchen items, menu item count, and today's revenue.
- 🔄 **Live Background Auto-Refresh**: 10-second background polling keeps kitchen updated without manual page reloads.

### 📊 3. Food Waste Analytics Dashboard (`log_waste.php`)
- 🗑️ **Food Waste Logger**: Log unserved food portions by category (*Overproduction*, *Spoilage*, *Preparation Error*, *Other*).
- 📈 **Visual Chart Analytics**: Interactive **Stacked Bar Chart** (Portions by reason & dish) and **Donut Chart** powered by Chart.js.
- 📅 **Time Period Filter**: Toggle insights by *Today*, *Last 7 Days*, or *Last 30 Days*.
- 💰 **Financial Impact Metrics**: Displays total financial waste loss (₹), top wasted item, and main waste reason.
- 📤 **CSV Data Export**: Download raw food waste records as `.csv` files for management reporting.

---

## 🛠️ Technology Stack

| Layer | Technology Used |
|---|---|
| **Frontend UI** | HTML5, CSS3, TailwindCSS (CDN), Custom Glassmorphism Styling |
| **Icons & Media** | Lucide Icons, Custom High-Res Dish Imagery |
| **Interactive Logic** | JavaScript (ES6+ Vanilla), Fetch API AJAX, QRCode.js, Chart.js |
| **Backend Engine** | PHP 8.2+ (Procedural + Prepared Statements MySQLi) |
| **Database Server** | MySQL / MariaDB |

---

## ⚙️ Installation & Local Setup

### Prerequisites
- Web Server with PHP support (**XAMPP**, **WAMP**, **Laragon**, or **MAMP**)
- MySQL / MariaDB Server

### 1. Database Configuration
1. Start your MySQL server and open **phpMyAdmin** (`http://localhost/phpmyadmin`).
2. Create a new database named **`arise`**.
3. Select `arise`, click **Import**, choose the included `arise.sql` file, and click **Execute**.

### 2. Project Deployment
Clone the repository to your local web root directory:

```bash
# XAMPP directory example:
cd C:\xampp\htdocs
git clone https://github.com/SHAYCORMAC85/SDS-web.git arise
```

Verify your MySQL connection details in `db.php`:
```php
<?php
$host = 'localhost';
$user = 'root';
$pass = ''; // Enter your MySQL password
$dbname = 'arise';

$conn = new mysqli($host, $user, $pass, $dbname);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
?>
```

### 3. Application URLs
Open your browser and navigate to:
- 🍽️ **Customer Web Portal**: [`http://localhost/arise/index.php`](http://localhost/arise/index.php)
- 👨‍🍳 **Kitchen Chef Dashboard**: [`http://localhost/arise/chef.php`](http://localhost/arise/chef.php)
- 📊 **Waste Analytics Dashboard**: [`http://localhost/arise/log_waste.php`](http://localhost/arise/log_waste.php)

---

## 📁 Repository Directory Map

```
SDS-web/
├── index.php                 # Customer table selection, ordering portal & tracking
├── chef.php                  # Kitchen chef admin dashboard
├── log_waste.php             # Food waste analytics & reporting
├── db.php                    # MySQL database connection configuration
├── get_menu.php              # AJAX API: Fetch menu items JSON
├── get_order_status.php      # AJAX API: Polling order status JSON
├── update_item_quantity.php  # AJAX API: Inventory stock updates
├── update_item_status.php    # AJAX API: Item status toggles
├── arise.sql                 # Complete MySQL database export schema
├── README.md                 # Project GitHub documentation
├── .gitignore                # Git repository ignore rules
├── ui-previews/              # Widescreen Desktop UI screenshots gallery
└── images/                   # Food item thumbnail photos
```

---

## 📤 Quick Push to GitHub

Run these commands inside your project folder to push to your repository:

```bash
git init
git add .
git commit -m "Initial commit: ARISE Smart Dining System (SDS)"
git branch -M main
git remote add origin https://github.com/SHAYCORMAC85/SDS-web.git
git push -u origin main
```

---

## 📜 License

This project is licensed under the **MIT License** — feel free to modify and use it for personal or commercial projects.
