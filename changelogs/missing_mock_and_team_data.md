# Missing Data Checklist — Team SNTCSSC & Mock Interview Historical Import

**Date:** 2026-12-09  
**Reference:** `TeamSntcsscSeeder` & `MockInterviewDataSeeder` (`v21.2.0`)

---

## 1. Team SNTCSSC Users (`TeamSntcsscSeeder`)

| Name | Designation | Missing Field(s) |
| :--- | :--- | :--- |
| **Shri Dushyant Nariala, IAS** | Chairman, SNTCSSC | Mobile number |
| **Shri Binayak Ghosh Choudhury, WBCS (Exe)** | Joint Course Director, SNTCSSC | Email *(currently using placeholder `jcd@sntcssc.in`)* & Mobile number |
| **Shri Shahidul Hasan, WBA&AS** | Financial Advisor, SNTCSSC | Email *(currently using placeholder `fa@sntcssc.in`)* |

---

## 2. Mock Interview Board Panelists (`interview_board_members`)

- **Missing Email (1 panelist):**
  - `Ms. Pushpa, IPS` *(phone is available, email is blank)*
- **Missing Phone:** None *(all 54 panelists have phone numbers)*.

---

## 3. Mock Interview Candidates (`Students Master`)

- **Missing Both Email & Phone (8 candidates)** *(currently created with `@mock-candidate.sntcssc.in` placeholder emails and no phone)*:
  1. `Arpita Mahato`
  2. `Avik Datta`
  3. `Meghna Chakravorty`
  4. `P Sai Kumari`
  5. `Praveen Kumar`
  6. `Sayantan Ghosh`
  7. `Tshering Dolma Bhutia`
  8. `Vatsal Mishra`
- **Duplicate Phone Number in Source Data (1 pair):**
  - `Debabrata Pramanik` and `Labh Jain` *(both listed with `+918287889717` in `MIS-2025-S01`)*. Please confirm the correct mobile number for `Labh Jain` (or `Debabrata Pramanik`).

---

## 4. Missing Video Recording URLs (38 Completed Appearances)

| Session Code | Date | Candidates Missing Recording URL |
| :--- | :--- | :--- |
| `MIS-2022-S01` | 2023-01-07 | `Ayan Kumar Mahato`, `Chaitanya Khemani` *(note: in the 2022 `.txt` file, both had the same YouTube link `Y0SciV0vgIY` or were missing in `v5`)* |
| `MIS-2022-S02` | 2023-01-14 | `Sourab Das` |
| `MIS-2022-S03` | 2023-01-27 | `Harsh Kumar Garg` |
| `MIS-2022-S04` | 2023-02-02 | `Anubhab Roy` |
| `MIS-2022-S05` | 2023-03-04 | `Chaitanya Khemani`, `Dr. Akanksha Jha`, `Ishan Sinha`, `Rishabh Singh`, `Sahars Kumar`, `Shubhabroto Mukherjee`, `Shubham Bhattacharya` |
| `MIS-2022-S06` | 2023-04-07 | `Sahars Kumar`, `Shubham Bhattacharya` |
| `MIS-2024-S04` | 2025-02-01 | `Avik Datta`, `Juhi Das`, `Meghna Chakravorty`, `P Sai Kumari`, `Praveen Kumar`, `Rajdeep Ghosh` *(recording links were blank in the 2024 `.txt` file)* |
| `MIS-2025-S02` | 2025-12-20 | `Akash Kumar Rai`, `Anniela Sherpa`, `Diksha Rai`, `Juhi Das`, `Labh Jain`, `Somali Mukherjee` |
| `MIS-2025-S03` | 2026-01-10 | `Abhiraj Mishra`, `Akash Kumar Rai`, `Debjyoti Halder`, `Geet Heliwal`, `Juhi Das`, `Somopriya Sett` |
| `MIS-2025-S04` | 2026-01-28 | `Abhiraj Mishra`, `Adrija Das Chowdhury`, `Antik Chattopadhyay`, `Diksha Rai`, `Raunak Agarwal`, `Somopriya Sett` |

---

## 5. Missing Evaluation Scores & Board Feedback

- **2022 Batch (`MIS-2022-S01` to `S06`):** Scores were only available for **33** appearances from `Database on Mock Interview - UPSC CSE 2022.xlsx`. Scores are missing for `MIS-2022-S04` (all 7), `MIS-2022-S05` (all 7), and 4 candidates across `S01`–`S03`.
- **2023, 2024, and 2025 Batches (`MIS-2023-S01` through `MIS-2025-S05`):** No evaluation scores (`interview_score`) or `board_feedback` records were included in the uploaded files.

---

## 6. Optional Operational Details (Defaults Used)

- **Session Room Numbers & Exact Slot Timings:** Source files had session dates without room numbers or individual slot start/end times, so default timings (`10:30` start, 30-min interview + 5-min buffer) were generated.
- **Online Meeting Links/Platforms:** For candidates marked `Online`, platform (`Zoom` / `Google Meet`) and meeting links were not present in the historical files.
