<?php

test('home redirects to the dashboard', function () {
    $this->get(route('home'))->assertRedirect(route('dashboard'));
});

test('guests are sent to the login page', function () {
    $this->get(route('dashboard'))->assertRedirect(route('login'));
});
