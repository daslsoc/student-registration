# Student Registration: care log

Plain-language record of the work on the school's student registration
system, for the Dhamma and Sinhala School of Canberra. Newest entry last. The
technical detail is in the project's history.

## Before November 2026: summary

The system was moved to PHP 8.4, the current version of the software it runs
on, and its dates and times were set to the correct time zone.

## 7 November 2026: more in the parents and children export

- The administrators' export of parents and children now includes each
  family's payment status and each child's student number.

## 26 and 28 November 2026: security updates

- Security updates to the software the system runs on (26 and 28 November, and
  again on 14, 17 and 18 December).

## 7 December 2026: card payments fixed

- **What was found.** From 6 December, online card payments for registration
  failed. Stripe, the payment service, had stopped accepting one of the
  settings the system sent.
- **What was changed.** The system now uses the setting Stripe accepts, so
  payments go through again.

## 18 December 2026: roll-over to the 2027 school year

- The system now keeps the school year as a setting. Registration, emails and
  the registration screens use it, instead of the calendar year.
- Each child now has a record of every year they have been enrolled. The
  "years attended" figure shows in the administrators' list and in the export.
  Records back to 2014 were rebuilt from the existing data, and are marked as
  estimates where the actual year was not recorded.
- Removing a child from a family now keeps their history.
- On 18 December the school year was set to 2027. 143 families were moved
  back to "pending" so they can enrol for 2027, and 151 children's class
  allocations were cleared. Past payments and enrolment history were kept. A
  full backup of the 2026 data was saved first.
- A link that had expired now takes people to the "retrieve my registration"
  page instead of an error page.
