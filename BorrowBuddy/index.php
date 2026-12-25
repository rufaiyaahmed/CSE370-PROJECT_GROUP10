<?php
/**
 * When the project folder is opened in the browser (for example
 * http://localhost/BorrowBuddy/ inside XAMPP htdocs), send the visitor to
 * the real website in the public/ folder.
 */
header('Location: public/');
exit;
