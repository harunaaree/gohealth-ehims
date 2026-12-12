# gohealth-ehims
Secure Electronic Health Information Management System for Gombe State Contributory Healthcare Management Agency
# Secure Electronic Health Information Management System (GOHEALTH EHIMS)

## Project Overview
The Secure Electronic Health Information Management System (EHIMS) is a web-based administrative prototype designed for the Gombe State Contributory Healthcare Management Agency (GOHEALTH), Nigeria.

The system aims to improve the management of beneficiary information through secure registration, record management, healthcare provider administration, reporting and accountability. It provides a centralised platform for authorised staff to manage beneficiary records and perform administrative activities according to their assigned roles and permissions.

## Key Features
- Secure user authentication and session management.
- Role-based access control for different categories of staff.
- Beneficiary registration and automatic beneficiary reference generation.
- Beneficiary record viewing, searching and editing.
- Healthcare provider management for facilities within Gombe State.
- Beneficiary identification card generation and printing.
- Administrative dashboards and reports.
- Audit logging for accountability and activity monitoring.
- Administrator-assisted password reset and compulsory password updates.
- Security measures including password hashing, CSRF protection, input validation and controlled access to system functions.

## Technologies Used
- PHP
- MariaDB / MySQL
- HTML5
- CSS3
- JavaScript
- XAMPP
- Visual Studio Code

## User Roles
The system supports five user roles:
1. Administrator
2. Enrolment Officer
3. Audit Officer
4. Reports Officer
5. General Staff

Each role has specific permissions that determine the functions and information it can access.

## Project Scope
The prototype focuses on administrative beneficiary information management within GOHEALTH and covers the 11 Local Government Areas of Gombe State.

It is not a full clinical Electronic Health Record (EHR) system. It does not provide clinical diagnosis, prescriptions, laboratory management or treatment services.

## Testing
The system was implemented and tested locally using XAMPP and synthetic data. All 23 documented functional test cases passed during the project's evaluation.

The prototype has not undergone independent penetration testing, formal security certification or production deployment.

## Installation and Setup
1. Install XAMPP on your computer.
2. Copy the project folder into the XAMPP `htdocs` directory.
3. Create the project database in MariaDB/MySQL.
4. Configure the database connection using your local database credentials.
5. Run the database migration scripts in the appropriate order.
6. Start Apache and MySQL from the XAMPP Control Panel.
7. Open the application through your browser using your local project URL.

## Important Notice
This project was developed for academic and research purposes as a postgraduate project. It is a prototype and should undergo further security assessment, usability evaluation and deployment preparation before being used with actual beneficiary information.

## Author
Developed as a postgraduate research project in Information Technology (ICT and Information Management).

**Project:** Design and Implementation of a Secure Electronic Health Information Management System for Gombe State Contributory Healthcare Management Agency (GOHEALTH).
