<?php
// get current user data
function currentUser(): ?array
{
    if (!isLoggedIn()) {
        return null;
    }
    return [
        'id'    => $_SESSION['user_id'],
        'name'  => $_SESSION['user_name']  ?? '',
        'email' => $_SESSION['user_email'] ?? '',
        'role'  => $_SESSION['user_role']  ?? '',
    ];
}

// create session of not already in one
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Check if already logged in
function isLoggedIn(): bool
{
    return isset($_SESSION['user_id']);
}

// Redirect to login page if not logged in
function requireLogin(string $location = 'homepage'): void
{
    if (!isLoggedIn()) {
        header('Location: ' . $location . '.php');
        exit;
    }
}

// Redirect to front page if logged in, but not an employee or admin
// function requireEmployeeOrAdmin(): void
// {
//     if (!isLoggedIn() || (currentUser()['role'] !== 'employee' && currentUser()['role'] !== 'admin')) {
//         header('Location: homepage.php');
//         exit;
//     }
// }

// Redirect to front page if logged in, but not an admin.
function requireAdmin(string $location = 'homepage'): void
{
    if (!isLoggedIn() || currentUser()['role'] !== 'admin') {
        header('Location: ' . $location . '.php');
        exit;
    }
}

// Redirect to front page if not logged in as a house owner.
function requireOwner(string $location = 'homepage'): void
{
    if (!isLoggedIn() || currentUser()['role'] !== 'owner') {
        header('Location: ' . $location . '.php');
        exit;
    }
}

// function orderRequireCustomer(string $location = 'homepage'): void
// {
//     if (isLoggedIn() && currentUser()['role'] !== 'employee' && currentUser()['role'] !== 'admin') {
//         // test
//     } else {
//         header('Location: ' . $location . '.php');
//     }
// }
