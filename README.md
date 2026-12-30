# DINECRAFT – Restaurant Website

A restaurant website built using WordPress, designed to provide a clean and responsive online experience for restaurant visitors.

## Project Overview

DINECRAFT is a locally developed WordPress restaurant website. The project uses Docker to run WordPress and MySQL in separate containers, making the development environment easier to manage and reproduce.

## Technologies Used

- WordPress
- PHP
- MySQL 8.0
- Docker
- Docker Compose
- Astra Theme
- Elementor
- Git & GitHub

## Project Structure

```text
DineCraft/
├── wp-content/
│   ├── plugins/
│   ├── themes/
│   └── uploads/
└── .gitignore
```

## Local Development Setup

### Prerequisites

- Docker Desktop
- Git

### Run the Project

1. Clone the repository:

```bash
git clone https://github.com/nishitaandhare/DineCraft.git
```

2. Navigate to the project directory:

```bash
cd DineCraft
```

3. Configure the WordPress and MySQL services using Docker Compose.

4. Start the containers:

```bash
docker compose up -d
```

5. Open the website:

```text
http://localhost:8080
```

## Docker Environment

The development environment uses:

- WordPress container for the application.
- MySQL container for database management.
- Docker volumes for persistent data storage.

## Version Control

Git is used for source code version control, and GitHub is used for repository hosting and project collaboration.

## Author

**Nishita Andhare**

WordPress Developer | PHP | Docker | Git & GitHub

