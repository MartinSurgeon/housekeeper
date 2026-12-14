<?php
// ---------------------------------------------------------------
// Settings. Change the database lines when you move to a live server.
// ---------------------------------------------------------------

const DB_HOST = '127.0.0.1';
const DB_PORT = 3306;
const DB_NAME = 'housekeeper';
const DB_USER = 'root';
const DB_PASS = '';

// Times shown in the app (completion and checking times) use Ghana time.
const APP_TIMEZONE = 'Africa/Accra';

// How long a phone stays signed in (one working shift).
const SESSION_HOURS = 12;

// Wrong PIN attempts before a person is locked out, and for how long.
const MAX_PIN_ATTEMPTS = 5;
const LOCK_MINUTES = 5;

// How long a phone remembers who last signed in on it, so next time
// they only type their PIN.
const REMEMBER_DAYS = 90;

// How often open Today, Week and locked apartment screens check for changes, in seconds.
const LIVE_SECONDS = 15;
