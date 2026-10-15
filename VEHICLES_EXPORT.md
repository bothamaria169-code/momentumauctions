# Vehicles Export List

This document lists the vehicles currently in the database along with their main images and gallery links.

## Vehicle Listings

### 1. 2019 Ford Everest 3.2 TDCi XLT Auto (ID: 7)
- **Year:** 2019
- **Mileage:** 116,294 km
- **Fuel:** Diesel
- **Transmission:** Automatic
- **Color:** Maroon
- **Main Image:** `uploads/auction_1765383817_69399e89cd254.jpg`
- **Gallery Images:**
  - `uploads/gallery_1765383817_69399e89d060a.jpg`
  - `uploads/gallery_1765383817_69399e89d09fb.jpg`
  - `uploads/gallery_1765383817_69399e89d0d93.jpg`

### 2. 2019 Ford Ranger 2.2 TDCi XL Auto Double-Cab (ID: 8)
- **Year:** 2019
- **Mileage:** 78,192 km
- **Fuel:** Diesel
- **Transmission:** Automatic
- **Color:** White
- **Main Image:** `uploads/auction_1765624128_693d4940bb68a.jpg`
- **Gallery Images:**
  - `uploads/gallery_1765624128_693d4940bdde4.jpg`
  - `uploads/gallery_1765624128_693d4940be1ef.jpg`

### 3. 2021 Ford Mustang 5.0 GT Auto (ID: 15)
- **Year:** 2021
- **Mileage:** 33,000 km
- **Fuel:** Petrol
- **Transmission:** Automatic
- **Color:** Red
- **Main Image:** `uploads/auction_1765635377_693d7531b0834.jpg`
- **Gallery Images:**
  - `uploads/gallery_1765635377_693d7531b23c2.jpg`
  - `uploads/gallery_1765635377_693d7531b2787.jpg`
  - `uploads/gallery_1765635377_693d7531b2ade.jpg`

### 4. 2023 BMW X3 xDrive20d M Sport (ID: 61)
- **Year:** 2023
- **Mileage:** 35,000 km
- **Fuel:** Diesel
- **Transmission:** Automatic
- **Color:** White
- **Main Image:** `uploads/auction_1765655939_693dc5836f413.jpg`
- **Gallery Images:**
  - `uploads/gallery_1765655939_693dc58371ef4.jpg`
  - `uploads/gallery_1765655939_693dc5837229c.jpg`

### 5. 2022 Toyota Hilux 2.8 GD-6 Legend RS 4x4 Double Cab (ID: 156)
- **Year:** 2022
- **Mileage:** 50,000 km
- **Fuel:** Diesel
- **Transmission:** Manual
- **Color:** Grey
- **Main Image:** `uploads/auction_1765797297_693fedb19d364.jpg`
- **Gallery Images:**
  - `uploads/gallery_1765797297_693fedb1a030a.jpg`
  - `uploads/gallery_1765797297_693fedb1a06df.jpg`

*(Note: This is a truncated list. The full database contains over 300 vehicles. For a complete export, please run the SQL query: `SELECT a.*, ag.image_url as gallery_image FROM auctions a LEFT JOIN auction_gallery ag ON a.id = ag.auction_id`)*
