# AQ 3 Housekeeping

The paper "Housekeeper cleaning checklist" as a phone-first web app.
Plain PHP 8 and MySQL, with no framework and no build step.

## Run it (XAMPP)

1. Start **Apache** and **MySQL** in the XAMPP control panel.
2. Import `database/schema.sql` in phpMyAdmin (Import tab), or run
   `mysql -u root < database/schema.sql`. It creates the `housekeeper` database
   and the 4 apartments with their 34 tasks each. Importing it again is safe.
3. Open <http://localhost/housekeeper/>. The first visit asks you to create the
   admin account (name, phone number, PIN). Then add your team on the **Staff** page,
   and set the usual rota on the **Assign** page.

**Upgrading an older install**: run each file once, in this order, if you haven't yet.

- `database/upgrade-phone-login.sql`: for installs made before phone sign-in. The first
  admin to open the app then adds their phone number, and adds everyone else's on **Staff**.
- `database/upgrade-assignments.sql`: for installs made before the Assign page.
  It only adds a table.
- `database/upgrade-rota.sql`: for installs made before the usual rota. It adds tables,
  and turns the most recent day you assigned into the usual rota, so it simply continues.
- `database/upgrade-problems.sql`: for installs made before the problems list and Redo.
  It adds tables, and puts problems already reported on the list, waiting for a reply.
  Run it before you copy in the new files.

Staff phones on the same Wi-Fi can use the app at `http://<this-PC's-IP>/housekeeper/`.
In the phone's browser menu, **Add to Home screen** opens it like an app.

Settings are in `includes/config.php`: database login, time zone, PIN lockout, how long a
phone remembers you, and how often screens refresh. The time zone is Ghana time
(`Africa/Accra`), and every time is shown on the 12-hour clock, for example 2:57 PM.

## Signing in

- Only phone numbers an admin saved on the **Staff** page can sign in, with their PIN.
- The number can be typed any way: `024 123 4567`, `0241234567` and `+233 24 123 4567`
  all find the same person (the last 9 digits are compared).
- A phone that signed in before only asks for the PIN ("Welcome back, Amina").
  **Not you?** switches person.
- When an admin adds someone, the app suggests a PIN and shows the sign-in details
  once, with a **Copy details** button to paste into a message.
- Easy PINs (1111, 1234…) are refused. 5 wrong PINs lock that person for 5 minutes.

## Who does what

**Admins** assign the work and check it. They don't tick tasks.

- **Assign**: set the **usual rota** once, and it continues every week by itself.
  You only come back when something changes.
  - For each apartment choose one housekeeper, or **Different people per room**, for
    example the washroom and kitchen to Amina and the living room and bedroom to Kojo.
  - **Same every day**, or **Different on some days**, for example Samuel covers the weekend.
  - **Starts**: today, or a later date such as the 1st of next month. The current rota runs
    until then and the new one takes over by itself. Past days keep their own record.
  - **One day only**: when someone is off, open that day under **Next 7 days** (or pick
    another day up to 4 weeks ahead) and change it. The usual rota continues the day after.
    **Use the usual rota** undoes the change.
  - The Assign page lists who does what in plain words, warns about apartments or rooms
    with no one, and shows the next 7 days with changed days marked.
- **Today**: the board of all 4 apartments and who is on each, apartments from the last
  7 days that are still to check, and open problems. The big button at the bottom says
  what needs you next: check an apartment, reply to problems, or assign.
- **Check**: open an apartment that is waiting, look through the rooms, then **Approve** it,
  or tap **Redo** on each task that isn't right and **Send back**.
  - The housekeeper sees those tasks unticked and marked Redo, and can't send again until
    they are ticked. A note is optional with Redo tasks, and needed without.
  - When it comes back, the redone tasks are marked for you.
  - A day that has passed can only be approved, not sent back.
- **Problems**: everything housekeepers report, until an admin marks it fixed. Approving
  the cleaning doesn't close a problem.
  - **Reply** to say what's happening. It then shows as Being fixed, and the housekeeper
    sees your reply on Today and on the task.
  - **Mark fixed** (with an optional note), or **Reopen** a fixed one.
- **Week**, **Print sheets** and **Staff**.

**Housekeepers** clean.

- Today shows only the apartments assigned to them, and what they are on tomorrow.
  If nothing is assigned, it says so, and it updates by itself when the admin assigns.
- They tick only their own rooms. Other people's rooms are shown but locked, with
  the name of the person who cleans them.
- When every task in the apartment is ticked, anyone on it can **Send for checking**.
  Until an admin checks it, the person who sent it can **Take it back**.
- If it is sent back, the tasks to redo are unticked and marked Redo. Tick them again,
  then send it again.
- **Problem** on a "check it works" line, or **Something else wrong in the room?** for
  anything else (with a note). A problem already on the list shows on its task with the
  admin's reply, so no one reports it twice. Today lists the problems they reported.
- Ticks are for today only.

| Paper form | App |
| --- | --- |
| One sheet per apartment | One tile per apartment on Today, coloured by status |
| A tick in the day's column | Tap a task. It saves at once |
| "Check if … works" lines | A **Problem** button records what's wrong (Not working, Leaking…) with a note. It stays on the problems list until fixed |
| Executed by / Time of completion | **Send for checking**. Name and time are filled in |
| Checked by / Time of checking | Admin **Approve** (a "Checked" stamp with initials and date), or **Send back** with the tasks to redo |
| Mon–Sun columns | **Week** grid, plus **Print sheets** in the paper layout |

Status words and colours, used everywhere:
Not started (white), Cleaning (yellow), Sent back (red), Waiting for check (blue), Approved (green).

## Design

The look is a housekeeping status board: white paper, black ink, and one solid colour
per status, like the coloured magnets on a hotel's room board. Apartment codes (DA, DB,
ST, EX) sit on black door plates. Names, counts and titles use the narrow Barlow
Condensed. Everything else uses Atkinson Hyperlegible Next, which is designed so
letters can't be confused.

Choices against cognitive overload:

- **One clear next step.** One big button at the bottom of Today: Start, Continue or
  Fix an apartment for housekeepers. For admins it is Check an apartment, Reply to
  problems, or Assign.
- **Only your work.** Housekeepers see only their apartments and their rooms.
- **One room at a time.** Room tabs stay at the top while you scroll. Long rooms are
  split into small groups. The bottom bar says how many are left and offers the next of
  your rooms.
- **The status band.** The top of each apartment says where it is, how many tasks are
  done, and what to do next, in the status colour.
- **No reloading to stay up to date.** Today, Week and locked apartments refresh
  themselves when anything changes, including new assignments.
- **Error prevention.** You can't send until every task is ticked, including the ones
  sent back. The list locks once sent. Send and Send back ask for confirmation, and
  Send back lists the tasks to redo first. **Take it back**, **Undo approval** and
  **Reopen** allow recovery.
- **Nothing gets lost.** Problems stay listed until fixed, and an apartment that wasn't
  checked on its day stays on Today for 7 days.
- **Accessible by default.**
  - Text is 17px or larger, and tap targets are 44px or larger.
  - Contrast meets WCAG AA in light and dark mode.
  - Status is never shown by colour alone: the word is always there.
  - The app works with a keyboard and a screen reader, and respects reduced motion.

## Files

```text
index.php      Today: the status board
unit.php       One apartment: status band, sign-off, room tabs, tasks, send / approve / send back
assign.php     Assign: the usual rota in words, the next 7 days, and one-day changes
rota.php       The usual rota: who cleans what on each weekday, from a start date
problems.php   The problems list: reply, mark fixed, reopen (admins)
week.php       Week grid (admins)          print.php   Printable weekly sheets (admins)
staff.php      Admins add people with phone number, role and PIN
me.php         Change PIN, sign out
login.php      Phone sign-in, first-run setup, one-time upgrade step
api.php        JSON endpoint for ticks, problem reports and live refresh
includes/      config, database, auth, data queries, rota, layout
database/      schema.sql (tables and checklist), upgrade files
assets/        app.css, app.js, fonts, icon
```

To change a task's wording, edit the `tasks` table (phpMyAdmin is fine).
`is_check = 1` shows the Problem button on that task.
