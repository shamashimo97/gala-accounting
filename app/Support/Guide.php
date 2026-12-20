<?php

namespace App\Support;

/**
 * The built-in guide: what each main page is for, when to use it, the steps, and what it does in the books.
 * Shown in the "How this page works" panel on the page itself and, all together, on the Guide page.
 * Plain words only: this is written for the accountant and the owner, not for developers.
 */
class Guide
{
    /**
     * @return array<string, array{title: string, routes: list<string>, link: string, for: string, when: string, steps: list<string>, books: string, tips?: list<string>}>
     */
    public static function topics(): array
    {
        return [
            'today' => [
                'title' => 'What to do now',
                'routes' => ['today'],
                'link' => 'today',
                'for' => 'One list of everything that is waiting for you, in the order it is best done, with a live count next to each step.',
                'when' => 'Start every working day here. At month end, work down the month-end part until every line is green.',
                'steps' => [
                    'Work from the top: a step with a number next to it is waiting for you.',
                    'Press Open to go straight to the right place, already filtered.',
                    'Come back here when you finish a step. A green tick means there is nothing left in it.',
                ],
                'books' => 'Nothing. This page only counts and links; it never posts anything.',
            ],
            'bank-cycles' => [
                'title' => 'Bank cycles',
                'routes' => ['bank.index', 'bank.cycles.*', 'bank.accounts'],
                'link' => 'bank.index',
                'for' => 'Seeing which bank statements are in and which periods can close. Each account has three statement cycles a month; where each one ends is set in Settings.',
                'when' => 'After each statement period ends, and at month end to check that every cycle is locked.',
                'steps' => [
                    'Upload the statement for every cycle marked Due or Overdue.',
                    'Confirm or explain its lines on Match review until "To confirm" and "Unmatched" are both 0.',
                    'Open the cycle and lock it. A cycle locks only when the bank balance and the ledger agree to the fils and nothing is left in suspense.',
                    'A month is closed when all its cycles, for every account, are locked.',
                ],
                'books' => 'Nothing is posted on this page. Locking freezes the cycle: its matches can no longer be changed unless the Owner unlocks it, with a reason that goes in the audit log.',
                'tips' => ['Cash and crypto accounts have no bank statement: record their movements by hand with "Record a cash movement" on this page.'],
            ],
            'bank-upload' => [
                'title' => 'Upload statement',
                'routes' => ['bank.upload', 'bank.imports.*'],
                'link' => 'bank.upload',
                'for' => 'Bringing a bank statement into the system. PDF, CSV, XLSX, MT940 and CAMT.053 all work.',
                'when' => 'As soon as a statement cycle ends (three times a month per account).',
                'steps' => [
                    'Choose the bank account and drop the file in.',
                    'Press "Read the statement". You see the file next to what was read, before anything is imported.',
                    'Check the opening and closing balance and the checks list. If the columns were read wrong, open "Reading settings" and map them, then "Read again".',
                    'Press Commit. You land on Match review with the new lines already matched where the system is sure.',
                ],
                'books' => 'Committing imports the bank lines only. Nothing reaches the ledger until a match is confirmed. Lines already held from an earlier upload are skipped, so uploading twice is safe.',
                'tips' => ['The original file is kept unchanged and every bank line links back to it.'],
            ],
            'bank-review' => [
                'title' => 'Match review',
                'routes' => ['bank.review'],
                'link' => 'bank.review',
                'for' => 'Saying what every bank line is. Bank lines are on the left; what they settle is on the right.',
                'when' => 'Right after each upload, until "To confirm" and "Unmatched" are both 0.',
                'steps' => [
                    'Start with "To confirm": the system found a match it is confident about. Tick "All suggested", check them by eye, press "Confirm selected".',
                    'Then go through "Unmatched", one line at a time. If an expected movement fits, tick it and press "Confirm and post".',
                    'If the bank shows a slightly different amount (a short payment, a channel fee, an FX difference), put the difference under Variance with a note.',
                    'If nothing was expecting the line, open "Nothing was expecting this line" and choose what it is: bank charges, a transfer between our accounts, a payout to a landlord, a payment for an owner, a refund, or Suspense if you do not know yet.',
                    '"Left to explain" must reach 0.00 before the line can be confirmed.',
                ],
                'books' => 'Each confirm posts one journal entry, dated the day the money moved in the bank. To undo, use Unmatch with a reason: the journal is reversed, nothing is deleted.',
                'tips' => [
                    'Keyboard: J next line, K previous, X select, C confirm this line, A confirm selected, / search.',
                    'The % on a suggestion is how sure the system is. 95% and above is matched automatically; below that, check it before confirming.',
                    'Type a word from the narrative in "Remember" and the same kind of line is recognised next time.',
                    'Suspense is a parking place. It has to be cleared before the cycle can be locked.',
                ],
            ],
            'bank-missing' => [
                'title' => 'Missing money and expected payouts',
                'routes' => ['bank.missing', 'bank.expected', 'bank.variances'],
                'link' => 'bank.missing',
                'for' => 'Money that should have arrived (channel payouts, guest payments) and has not, and what is due in or out in the coming days.',
                'when' => 'Once a week, and before locking a month.',
                'steps' => [
                    'Look at the oldest items first: they are the ones a channel or guest has not paid.',
                    'If the money came in cash or another way, settle it by hand with the proof.',
                    'If it will never come, write it off with a reason.',
                ],
                'books' => 'Settling or writing off posts a journal. Write-offs need a reason and show in the audit log.',
            ],
            'payouts' => [
                'title' => 'Payouts',
                'routes' => ['payouts.*'],
                'link' => 'payouts.index',
                'for' => 'Who is owed what, and the record of each transfer to a landlord.',
                'when' => 'On the payout cycle: stays from the 15th to the 14th, paid on the 15th.',
                'steps' => [
                    'Check "Balances held for landlords": Payable is what can go out now. Money for stays not yet invoiced is kept back.',
                    'Make the transfer in the bank. The app never moves money.',
                    'Either press "Record payout" here with the bank reference and proof, or, once the bank statement with the transfer is uploaded, explain that bank line as "Payout to a landlord" on Match review. The bank line is then the proof.',
                ],
                'books' => 'A payout moves money from the landlord\'s balance (what Gala holds for them) to paid. A wrong payout is reversed, never deleted.',
                'tips' => ['Owner payout cycles (under Control) checks that, for each owner, what was owed for the cycle less what was paid comes to zero.'],
            ],
            'expenses' => [
                'title' => 'Company expenses',
                'routes' => ['expenses.index', 'expenses.create', 'expenses.show', 'expenses.edit', 'suppliers.*'],
                'link' => 'expenses.index',
                'for' => 'Gala Guests\' own costs (not costs charged to owners: those are Owner expenses).',
                'when' => 'When a supplier invoice arrives.',
                'steps' => [
                    'Press "Book expense", choose the supplier, enter the invoice number and date, and attach the invoice.',
                    'Add one line per cost with its category and VAT treatment. Leave VAT empty to use 5%.',
                    'Save the draft, then press "Post expense".',
                    'Record the payment when it is made, or let the bank match close it.',
                ],
                'books' => 'A draft does nothing. Posting books the cost and the input VAT. A posted expense can only be reversed, never edited, so the books keep a trail.',
                'tips' => ['The supplier\'s invoice must be attached before an expense can be posted: that is what the FTA asks for to reclaim the VAT.'],
            ],
            'recurring' => [
                'title' => 'Recurring bills',
                'routes' => ['expenses.recurring*'],
                'link' => 'expenses.recurring',
                'for' => 'Bills that repeat every month (Hostaway, PriceLabs, the revenue manager, the accountant, SwiftStay and so on), and whether each month is paid.',
                'when' => 'Once a month, after the bank statements are in.',
                'steps' => [
                    'Press "Book all from bank": every bill whose payment is already on a bank statement is booked and paid in one go.',
                    'For what is left, press "Mark paid" and fill the date and reference.',
                    'The bottom of the page lists payments that repeat on the bank but are not set up yet: press Add to make them recurring bills.',
                ],
                'books' => '"Mark paid" books the month\'s expense and its payment in one step.',
            ],
            'expense-register' => [
                'title' => 'Expense register',
                'routes' => ['expenses.register'],
                'link' => 'expenses.register',
                'for' => 'Every posted company expense under its permanent register number (PUR-000001 upwards, gapless, in the order it was recorded), the VAT return its input VAT is claimed in, and whether that return is filed. For the VAT return, corporate tax and an FTA audit.',
                'when' => 'Before preparing each VAT return, and at year end for corporate tax.',
                'steps' => [
                    'Book each bill under Company expenses with its file (and the Google Drive link). If it arrived late, fill "Invoice received on".',
                    'On posting, the input VAT goes to the first open return it may go in: the period the invoice was received, or the next one (FTA rule). Older VAT is listed as "needs a voluntary disclosure" and is never put in Box 9.',
                    'To move a claim, open the expense and use "Input VAT claim". Once its return is filed the claim is locked: it cannot move or be claimed twice.',
                    'The numbering check at the top must say passed. Download the CSV for the accountant.',
                ],
                'books' => 'A claim in a later period parks the VAT in 1305 Input VAT – awaiting claim, then moves it to 1300 inside the claim period, so Box 9 always ties to the ledger.',
            ],
            'owner-expenses' => [
                'title' => 'Owner expenses',
                'routes' => ['owner-expenses.*', 'expense-sheets.*'],
                'link' => 'owner-expenses.index',
                'for' => 'Costs and extras charged to owners (repairs, supplies, cleaning extras), from Hostaway "Expenses & Extras", from an expense sheet (SOA), or entered by hand.',
                'when' => 'Once a month, before the property statements are finalised.',
                'steps' => [
                    'Press "Pull from Hostaway" for the month.',
                    'If you have an expense sheet or SOA, upload it and press "Read sheet". Green lines matched a property for sure and are ticked; amber lines need you to pick the property. Nothing is saved until you press "Apply ticked lines".',
                    'Tick "No property yet" to see lines without a property and set one.',
                    'Exclude a line that should not be charged, with a reason.',
                ],
                'books' => 'Owner expenses go on the monthly property statement only. They never reach the ledger, VAT or invoices.',
            ],
            'statements' => [
                'title' => 'Owner and property statements',
                'routes' => ['statements.*', 'property-statements.*'],
                'link' => 'property-statements.index',
                'for' => 'What each property earned in the month, and what each owner is owed. Property statements are per unit; the owner statement adds up the owner\'s units.',
                'when' => 'In the first days of the month, for the month that just ended. Property statements are generated automatically on the 1st.',
                'steps' => [
                    'Open Property statements. Each must show the reconciliation with Hostaway in green. A red difference also appears on Discrepancies.',
                    'Check the owner expenses for the month are in, then finalise each property statement.',
                    'Open Owner statements and finalise each owner\'s statement. It is built from the landlord\'s ledger, so it always equals it.',
                    'Lock the statement and the month when the owner has it.',
                ],
                'books' => 'Statements post nothing; they read the ledger. Finalising freezes the figures and makes the PDF. Locking also locks the month, so the PDF the owner got stays true.',
                'tips' => ['To change a finalised statement, reopen it as a draft with a reason.'],
            ],
            'vat' => [
                'title' => 'VAT',
                'routes' => ['vat.*'],
                'link' => 'vat.index',
                'for' => 'The quarterly VAT201 return for Gala Guests and for each VAT-registered landlord, the FTA audit file and the registration watch.',
                'when' => 'After each quarter ends. The return and the payment are due by the 28th day after the quarter.',
                'steps' => [
                    'Open the quarter. Check each box: press a box to see every document behind it.',
                    'Add an adjustment if something has to change, with its reason.',
                    'The accountant signs off, then the return is marked ready to file.',
                    'Open the EmaraTax filing sheet: it shows the VAT201 in the same boxes and order as EmaraTax, with a Copy button for each figure.',
                    'File on EmaraTax, then record the filing with the FTA reference and acknowledgment. This locks the period.',
                    'Record the payment when it is made.',
                ],
                'books' => 'For Gala Guests, recording the filing posts the closing journal that moves the quarter\'s VAT to the amount due to the FTA, and recording the payment posts the payment. For a landlord, the app keeps the filing record only. Nothing is ever sent to the FTA from here.',
            ],
            'reconciliation' => [
                'title' => 'Controls',
                'routes' => ['reconciliation.*', 'reconcile.*', 'discrepancies.*'],
                'link' => 'discrepancies.index',
                'for' => 'Checks that catch money in the wrong place: Hostaway against the books (Discrepancies), Tourism Dirham collected against paid, owner payout cycles, and cleaning charges.',
                'when' => 'Discrepancies daily; the rest once a month before closing.',
                'steps' => [
                    'Clear Discrepancies first: each is a difference between Hostaway and what was invoiced or booked.',
                    'On each control page, the net should be zero. Any difference is listed with the bookings behind it.',
                ],
                'books' => 'These pages only check. Resolving a discrepancy records its status and your note; the fix itself is made where the money is.',
            ],
        ];
    }

    /** @return array<string, string> */
    public static function glossary(): array
    {
        return [
            'Bank cycle' => 'One statement period of one bank account. There are three a month; where each ends is set in Settings.',
            'Client money' => 'Money Gala Guests holds for landlords. It is kept apart from Gala\'s own money, in its own bank account and in its own book.',
            'Expected movement' => 'Money the system knows should go in or out of the bank (a channel payout, a guest payment, a bill). Bank lines are matched against these.',
            'Suggested match' => 'A pairing the system found between a bank line and an expected movement. The % says how sure it is; it only counts once you confirm it.',
            'Variance' => 'The part of a bank line that differs from what was expected, such as a channel fee or an FX difference. Each gets its own journal and a note.',
            'Suspense' => 'A temporary place for a bank line nobody can explain yet. It must be cleared before the cycle can be locked.',
            'Lock' => 'Freezing a cycle, statement, month or VAT period so it cannot change. Only the Owner can unlock, with a reason that is kept in the audit log.',
            'Payable' => 'What can be paid to a landlord now. Money for stays that are not invoiced yet is kept back until they are.',
            'Pro forma' => 'A provisional invoice for a stay. It converts to a tax invoice on its conversion date.',
            'Owner expense' => 'A cost charged to an owner. It is shown on the property statement only and is never in the ledger or VAT.',
            'Journal entry' => 'The record in the ledger of one money event, with equal debits and credits. Every confirmed bank match, posted expense and payout creates one.',
            'Reverse' => 'Undoing something by posting its mirror image. Nothing in the books is ever deleted.',
            'VAT201' => 'The UAE quarterly VAT return filed on EmaraTax.',
            'Hold back' => 'Owner money kept back from a payout because the stay it belongs to has not been invoiced yet.',
        ];
    }

    /** The month end, in order. Each step names the topic that explains it. @return list<array{0: string, 1: string}> */
    public static function monthEnd(): array
    {
        return [
            ['Upload every bank statement of the month and match every line.', 'bank-review'],
            ['Clear suspense and lock every bank cycle.', 'bank-cycles'],
            ['Book the month\'s recurring bills from the bank.', 'recurring'],
            ['Pull owner expenses from Hostaway and apply any expense sheet.', 'owner-expenses'],
            ['Clear Discrepancies.', 'reconciliation'],
            ['Finalise the property statements, then the owner statements.', 'statements'],
            ['Pay landlords and record the payouts.', 'payouts'],
            ['At quarter end, prepare, file and pay the VAT201.', 'vat'],
        ];
    }

    public static function forRoute(?string $name): ?array
    {
        if ($name === null) {
            return null;
        }

        foreach (self::topics() as $key => $topic) {
            foreach ($topic['routes'] as $pattern) {
                if (\Illuminate\Support\Str::is($pattern, $name)) {
                    return $topic + ['key' => $key];
                }
            }
        }

        return null;
    }
}
