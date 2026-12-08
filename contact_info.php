<?php
/**
 * contact_info.php
 * ------------------------------------------------------------------
 * EDIT ONLY THIS FILE to change the group's contact details.
 * Anything left as '' is hidden automatically on the Contact page.
 * Used by: login.php (footer link) and contact.php (full page).
 */

$GROUP_CONTACT = [
    'system_name' => 'Palay Seed Distribution & Traceability System',
    'group_name'  => 'Proponents: Vincent A. Molleno & Lovely T. Villafranca',
    'course'      => 'IT 116: System Analysis and Design • BSIT-3A',
    'school'      => '',                                // optional: add your school/department

    // Shown as the main inquiry contacts
    'email'       => '',                                // optional shared group email
    'phone'       => '',                                // optional shared group number
    'facebook'    => '',                                // e.g. https://facebook.com/yourpage
    'github'      => '',                                // e.g. https://github.com/yourrepo
    'hours'       => '',                                // e.g. Mon–Fri, 8:00 AM – 5:00 PM

    // One entry per member (email/phone optional)
    'members' => [
        ['name' => 'Vincent A. Molleno',    'role' => 'Developer', 'email' => 'vincent.molleno.777@gmail.com', 'phone' => '0907 441 5165'],
        ['name' => 'Lovely T. Villafranca', 'role' => 'Developer', 'email' => 'lovelyvillafranca03@gmail.com', 'phone' => '0951 299 3579'],
    ],
];

if (!function_exists('contact_h')) {
    function contact_h($v): string {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}