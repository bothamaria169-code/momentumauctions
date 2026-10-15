# 🚀 Quick Start Guide - Auth0 Setup

## ⏱️ 15-Minute Setup

Follow these steps in order:

---

## Step 1: Find Your Auth0 Domain (2 minutes)

1. Go to [Auth0 Dashboard](https://manage.auth0.com)
2. Click **Applications** → **Applications** in the left sidebar
3. Click on your **Momentum Auctions** application
4. Go to **Settings** tab
5. Look for the **Domain** field
6. Copy it (looks like: `dev-xxxxx.auth0.com`)

**Write it here:** `_______________________________`

---

## Step 2: Update auth0_config.php (1 minute)

1. Open `auth0_config.php` file
2. Find this line:
   ```php
   define('AUTH0_DOMAIN', 'YOUR_AUTH0_DOMAIN.auth0.com');
   ```
3. Replace `YOUR_AUTH0_DOMAIN` with your actual domain
4. Example:
   ```php
   define('AUTH0_DOMAIN', 'dev-abc123.auth0.com');
   ```
5. **Save the file**

---

## Step 3: Configure Auth0 Application URLs (3 minutes)

Still in Auth0 Dashboard → Applications → Your App → Settings:

1. Scroll down to **Application URIs** section

2. In **Allowed Callback URLs**, paste:
   ```
   http://localhost/callback.php
   http://localhost/momentum-auctions/callback.php
   ```
   (Adjust path if your files are elsewhere)

3. In **Allowed Logout URLs**, paste:
   ```
   http://localhost/login.php
   http://localhost/momentum-auctions/login.php
   ```

4. In **Allowed Web Origins**, paste:
   ```
   http://localhost
   ```

5. Click **Save Changes** at the bottom

---

## Step 4: Run Database Migration (2 minutes)

1. Open **phpMyAdmin** or your MySQL tool
2. Select `momentum_auction` database
3. Go to **SQL** tab
4. Paste this SQL:

```sql
ALTER TABLE users 
ADD COLUMN IF NOT EXISTS auth0_user_id VARCHAR(255) NULL UNIQUE,
ADD COLUMN IF NOT EXISTS profile_picture VARCHAR(500) NULL,
ADD COLUMN IF NOT EXISTS last_login DATETIME NULL;

ALTER TABLE users 
MODIFY COLUMN password VARCHAR(255) NULL;
```

5. Click **Execute** / **Go**

---

## Step 5: Create Required Files (5 minutes)

You need to create these 3 files in your project folder:

### File 1: `auth0_config.php`
Copy from the artifacts provided above (with your domain updated)

### File 2: `callback.php`
Copy from the artifacts provided above

### File 3: `logout.php`
Copy from the artifacts provided above

### File 4 (Optional): `verify_setup.php`
Copy from artifacts to test your setup

---

## Step 6: Test Setup (2 minutes)

1. Visit: `http://localhost/verify_setup.php`
2. Check all items are ✅ green
3. Fix any ❌ errors shown
4. When all green, click "Go to Login Page"

---

## Step 7: Test Login Flow

1. Go to `http://localhost/login.php`
2. Click **"Continue with Auth0"**
3. Create an account or login
4. You should be redirected back
5. Check your database - new user should appear!

---

## ✅ Success Checklist

- [ ] Found my Auth0 Domain
- [ ] Updated `auth0_config.php` with domain
- [ ] Added callback URLs in Auth0
- [ ] Ran database migration SQL
- [ ] Created `auth0_config.php` file
- [ ] Created `callback.php` file
- [ ] Created `logout.php` file
- [ ] Ran `verify_setup.php` - all checks passed
- [ ] Tested login with Auth0
- [ ] User created in database
- [ ] Can logout successfully
- [ ] Deleted `verify_setup.php` (for security)

---

## 🆘 Quick Troubleshooting

### "Callback URL mismatch"
→ Check that URLs in Auth0 match EXACTLY (no extra slashes)

### "Domain not configured"
→ Update AUTH0_DOMAIN in auth0_config.php

### "Database error"
→ Run the SQL migration

### "CURL error"
→ Enable PHP CURL extension in php.ini

---

## 📞 Need Help?

1. Run `verify_setup.php` to diagnose issues
2. Check Auth0 Dashboard → Monitoring → Logs
3. Check PHP error logs
4. Refer to the full README.md for detailed troubleshooting

---

## 🎯 Your Credentials Summary

```
Auth0 Domain: _________________ (from Step 1)
Client ID: YCBsiMxRzyqsZWv9fa3DP0lQ7wp6btc4
Client Secret: (already in auth0_config.php)
API Audience: https://api.momentumauctions.co.za
```

---

**Estimated Time:** 15 minutes
**Difficulty:** Easy
**Status:** Ready to start! 🚀