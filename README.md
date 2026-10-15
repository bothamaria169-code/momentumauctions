# Momentum Auction Project Structure

This project is a web-based auction platform for vehicles. Below is the file structure and a brief description of the key components.

## Directory Structure

```
C:\xampp\htdocs\mom\
├───api\                        # API endpoints for authentication and live updates
│   ├───auth_handler.php
│   └───get_auction_updates.php
├───classes\                    # Core logic and database interaction classes
│   ├───Auction.php             # Auction-specific logic
│   ├───AuctionLogic.php        # Business logic for auctions
│   ├───Auth.php                # Authentication handling
│   ├───Database.php            # Database connection and queries
│   └───DateTimeHelper.php      # Helper for date/time operations
├───config\                     # Configuration files
│   └───database.php            # Database credentials and connection settings
├───logo\                       # Project logos and branding assets
├───uploads\                    # Uploaded images (main images and gallery)
│   ├───auction_[timestamp]_[id].jpg  # Main item images
│   └───gallery_[timestamp]_[id].jpg  # Additional gallery images
├───vendor\                     # Composer dependencies
│
# Root Level PHP Files (Main Application Pages)
├───admin_dashboard.php         # Admin control panel
├───auction_page.php            # Individual auction viewing page
├───auction.php                 # Auction listing/management logic
├───auctions.php                # Browse all auctions
├───index.php                   # Homepage
├───login.php                   # User login page
├───register.php                # User registration page
├───user_dashboard.php          # User profile and activity dashboard
│
# SQL Files (Database Schema and Data)
├───auctions.sql                # Table structure and data for auctions
├───bids.sql                    # Table structure for bids
├───momentum.sql                # Full database dump including gallery
├───momentum_auction_schema.json # JSON representation of the database schema
├───users.sql                   # Table structure for users
└───...
```

## Database Schema & Image Mapping

### 1. Main Vehicle Image
The primary image for each vehicle is stored in the `auctions` table under the `image_url` column.
- **Table:** `auctions`
- **Column:** `image_url`
- **Path Format:** `uploads/auction_[timestamp]_[hash].jpg`

### 2. Gallery Images
Additional images for a vehicle are stored in the `auction_gallery` table.
- **Table:** `auction_gallery`
- **Link:** `auction_id` references `auctions.id`
- **Column:** `image_url`
- **Path Format:** `uploads/gallery_[timestamp]_[hash].jpg`

## Vehicle Export
A summary of vehicles and their associated gallery images has been generated in [VEHICLES_EXPORT.md](./VEHICLES_EXPORT.md).
