<?php
/** Public website footer. Closes the tags opened in header.php. */
?>
</main>

<footer class="site-footer">
    <div class="container footer-grid">
        <div class="footer-about">
            <a class="brand brand-light" href="<?= url('index.php') ?>">
                <img src="<?= asset('images/logo.svg') ?>" alt="" width="34" height="34">
                <span class="brand-text">Borrow<span>Buddy</span></span>
            </a>
            <p>Borrow what you need, lend what you don't. A simple way for university students to share
               calculators, textbooks, lab kits and stationery.</p>
        </div>
        <div>
            <h4>Explore</h4>
            <a href="<?= url('items.php') ?>">Browse items</a>
            <a href="<?= url('lend_item.php') ?>">Lend an item</a>
            <a href="<?= url('borrow_item.php') ?>">Borrow an item</a>
        </div>
        <div>
            <h4>My requests</h4>
            <a href="<?= url('track_request.php') ?>">Track a request</a>
            <a href="<?= url('damage_response.php') ?>">Damage report response</a>
            <a href="<?= url('admin/login.php') ?>">Administrator login</a>
        </div>
        <div>
            <h4>Borrowing rules</h4>
            <p>Late returns cost <strong><?= e(format_money(DAILY_FINE_RATE)) ?></strong> per day.
               Borrowing starts when an administrator approves your request.</p>
        </div>
    </div>
    <div class="container footer-bottom">
        <span>&copy; <?= date('Y') ?> BorrowBuddy</span>
        <span>CSE370 Database Systems Project</span>
    </div>
</footer>

<script src="<?= asset('js/main.js') ?>"></script>
</body>
</html>
