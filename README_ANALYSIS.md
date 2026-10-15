# Momentum Auctions: System Analysis & Migration Guide

This document explains the architecture of the Momentum Auctions platform, specifically focusing on how vehicle data is stored, how images are named and uploaded, and how the database tables (headers) connect to each other.

---

## 1. Database Architecture & Relationships

The system uses a relational MySQL database with the following primary tables and connections:

### Primary Table: `auctions`
This is the central table for all vehicle listings.
*   **`id`**: Primary Key.
*   **`make_id`**: Foreign Key connecting to `makes.id`.
*   **`sold_to_user_id`**: Foreign Key connecting to `users.id` (records who won the auction).
*   **`status`**: Enum (`active`, `pending`, `closed`).

### Supporting Tables
*   **`makes`**: Stores vehicle manufacturers (e.g., Toyota, Ford).
    *   *Connection:* Linked to `auctions.make_id`.
*   **`auction_gallery`**: Stores secondary images for a specific vehicle.
    *   *Connection:* `auction_id` links to `auctions.id`.
*   **`bids`**: Records every bid placed on a vehicle.
    *   *Connection:* `auction_id` links to `auctions.id`; `user_id` links to `users.id`.
*   **`users`**: Stores account information for both Admins and Bidders.
    *   *Connection:* Primary identity for all transactional actions.
*   **`user_win_notifications`**: Logs when a user has been notified of a win.
    *   *Connection:* Linked via `auction_id` and `user_id`.

---

## 2. Vehicle Upload & Naming Structure

Images are managed via `process_auction.php` and stored in the `uploads/` directory.

### Upload Process
1.  **Main Image:** Uploaded via the `image` field during auction creation/editing.
2.  **Gallery Images:** Multiple files can be uploaded via the `gallery[]` field.
3.  **Storage:** All images are moved to the `uploads/` folder using the `move_uploaded_file()` function.

### Naming Convention
The system uses a prefix-based naming strategy to prevent collisions and identify file types:

| File Type | Pattern Structure | Example |
| :--- | :--- | :--- |
| **Main Image** | `auction_[uniqid].[ext]` | `auction_69399e89cd254.jpg` |
| **Gallery Image** | `gallery_[auction_id]_[uniqid].[ext]` | `gallery_7_69399e89cdd82.jpg` |
| **Legacy/Other** | `[timestamp]_[uniqid].[ext]` | `1765383817_69399e89cd254.jpg` |

*   **`uniqid()`**: A PHP-generated 13-character hexadecimal string based on the current time in microseconds.
*   **`[timestamp]`**: Some legacy files include a Unix timestamp prefix for further uniqueness.

---

## 3. Migration Considerations

When moving these files to a different MySQL instance:

1.  **Path Integrity:** Ensure the `image_url` columns in the `auctions` and `auction_gallery` tables match the actual relative paths on the new server (e.g., `uploads/filename.jpg`).
2.  **ID Mapping:** If IDs change during migration, the `auction_id` in `auction_gallery` and `bids` must be updated to match the new `auctions.id`.
3.  **Folder Permissions:** The `uploads/` directory on the new server must have write permissions (`775` or `777`) for the PHP process to handle new uploads.
4.  **Reference Checks:** Before deleting any files in `uploads/`, check both `auctions.image_url` and `auction_gallery.image_url` to ensure no active records are broken.
