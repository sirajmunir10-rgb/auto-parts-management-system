# Auto Parts Management System

A complete PHP and MySQL-based web application designed to manage the daily operations of an auto parts business.

The system provides separate Owner and Shopkeeper panels with role-based access and a clean, modern interface.

## Project Overview

The Auto Parts Management System helps manage products, inventory, purchases, sales, customers, shopkeepers and business activities from one centralized application.

## Features

### Owner Panel
- Dashboard and business overview
- Product management
- Category management
- Customer management
- Shopkeeper management
- Purchase and inventory management
- Sales management
- Reports
- Activity logs
- System settings

### Shopkeeper Panel
- Shopkeeper dashboard
- New sales
- Sales history
- Customer sales records
- Receipt generation
- Role-based access

### Security
- Login authentication
- Role-based access control
- Session management
- Protected administrative pages
- Database access using PHP PDO

## Technologies Used

- PHP
- MySQL
- HTML5
- CSS3
- JavaScript
- Bootstrap
- Font Awesome
- XAMPP

## Project Structure

```text
auto-parts-management-system/
│
├── admin/
├── assets/
├── auth/
├── config/
├── customers/
├── includes/
├── shopkeeper/
│
├── .gitignore
└── README.md
```

## Installation Guide

### Requirements
- XAMPP
- PHP
- MySQL
- Web browser

### Setup Instructions

1. Install and start Apache and MySQL using XAMPP.
2. Clone or download this repository.
3. Place the project folder inside:

   `C:\xampp\htdocs\`

4. Create a new MySQL database using phpMyAdmin.
5. Configure your local database connection in:

   `config/database.php`

6. Import your project's database SQL structure and required tables.
7. Open the application in your browser:

   `http://localhost/auto_parts/`

8. Log in using your configured application account.

**Note:** The database configuration file and database credentials are intentionally excluded from this repository. Database tables and initial data must be configured separately.

## Developer

**Siraj Munir**

Full Stack Web Developer

GitHub: [sirajmunir10-rgb](https://github.com/sirajmunir10-rgb)

## Project Status

Completed — Portfolio Project

---

This project was developed as a practical full-stack web development project using PHP and MySQL.
## Application Screenshots

### Owner Dashboard
![Owner Dashboard](screenshots/owner-dashboard.png)

### Shopkeeper Dashboard
![Shopkeeper Dashboard](screenshots/shopkeeper-dashboard.png)

### Sales Management
![Sales Management](screenshots/sales-page.png)