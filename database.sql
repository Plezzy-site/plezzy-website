-- ==============================================================================
-- PLEZZY PRODUCTION DATABASE SCHEMA (HOSTINGER MYSQL / MARIADB COMPATIBLE)
-- Character Set: utf8mb4 (Supports Emojis, Currency Signs & Full International Text)
-- Collation: utf8mb4_unicode_ci
-- ==============================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Automatically select the Hostinger Plezzy database
CREATE DATABASE IF NOT EXISTS `u364814416_Plezzy` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `u364814416_Plezzy`;

-- ------------------------------------------------------------------------------
-- 1. TABLE: products
-- Stores the complete product catalog, pricing, availability, and media
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `products` (
  `id` VARCHAR(64) NOT NULL,
  `slug` VARCHAR(128) NOT NULL,
  `name` VARCHAR(191) NOT NULL,
  `subtitle` TEXT DEFAULT NULL,
  `category` VARCHAR(64) DEFAULT 'STANDARD',
  `badge` VARCHAR(64) DEFAULT NULL,
  `role` VARCHAR(191) DEFAULT NULL,
  `tagline` TEXT DEFAULT NULL,
  `price_inr` INT(11) NOT NULL DEFAULT 0,
  `original_inr` INT(11) NOT NULL DEFAULT 0,
  `price_usd` VARCHAR(32) DEFAULT '$0.00',
  `rating` DECIMAL(3,1) DEFAULT 5.0,
  `reviews_count` INT(11) DEFAULT 0,
  `image` VARCHAR(255) NOT NULL,
  `images_json` LONGTEXT DEFAULT NULL,
  `shades_json` LONGTEXT DEFAULT NULL,
  `categories_json` LONGTEXT DEFAULT NULL,
  `desc1` LONGTEXT DEFAULT NULL,
  `desc2` LONGTEXT DEFAULT NULL,
  `accordions_json` LONGTEXT DEFAULT NULL,
  `availability` ENUM('in_stock', 'low_stock', 'pre_order', 'out_of_stock') DEFAULT 'in_stock',
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_product_slug` (`slug`),
  KEY `idx_product_availability` (`availability`),
  KEY `idx_product_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 2. TABLE: orders
-- Stores discreet orders, customer delivery info, line items, and tracking
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `orders` (
  `id` VARCHAR(64) NOT NULL,
  `order_number` INT(11) NOT NULL AUTO_INCREMENT,
  `customer_name` VARCHAR(191) NOT NULL,
  `customer_email` VARCHAR(191) NOT NULL,
  `customer_phone` VARCHAR(64) NOT NULL,
  `address` TEXT NOT NULL,
  `apartment` VARCHAR(128) DEFAULT NULL,
  `city` VARCHAR(100) NOT NULL,
  `state` VARCHAR(100) NOT NULL,
  `pincode` VARCHAR(32) NOT NULL,
  `country` VARCHAR(64) NOT NULL DEFAULT 'India',
  `stealth_instructions` TEXT DEFAULT NULL,
  `items_json` LONGTEXT NOT NULL,
  `subtotal` INT(11) NOT NULL DEFAULT 0,
  `discount` INT(11) NOT NULL DEFAULT 0,
  `discount_code` VARCHAR(64) DEFAULT NULL,
  `shipping_cost` INT(11) NOT NULL DEFAULT 0,
  `total_amount` INT(11) NOT NULL DEFAULT 0,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'INR',
  `payment_method` VARCHAR(32) NOT NULL DEFAULT 'Card',
  `payment_status` VARCHAR(64) NOT NULL DEFAULT 'Paid',
  `order_status` ENUM('processing', 'confirmed', 'shipped', 'delivered', 'cancelled') NOT NULL DEFAULT 'processing',
  `carrier` VARCHAR(128) NOT NULL DEFAULT 'BlueDart Discreet Express',
  `tracking_number` VARCHAR(128) DEFAULT NULL,
  `estimated_delivery` VARCHAR(64) DEFAULT '2-3 Business Days',
  `packaging_type` VARCHAR(128) DEFAULT '100% Plain Unmarked Eco-Kraft Box',
  `billing_descriptor` VARCHAR(128) DEFAULT 'PLZ-WLNS CO',
  `admin_notes` TEXT DEFAULT NULL,
  `origin_ip` VARCHAR(64) DEFAULT NULL,
  `origin_city` VARCHAR(100) DEFAULT NULL,
  `origin_region` VARCHAR(100) DEFAULT NULL,
  `origin_country` VARCHAR(64) DEFAULT 'India',
  `device` VARCHAR(128) DEFAULT NULL,
  `user_agent` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_order_number` (`order_number`),
  KEY `idx_customer_email` (`customer_email`),
  KEY `idx_customer_phone` (`customer_phone`),
  KEY `idx_order_status` (`order_status`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=1001 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 3. TABLE: customers
-- Aggregate customer profiles, lifetime spend, order count, and addresses
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `customers` (
  `id` VARCHAR(64) NOT NULL,
  `full_name` VARCHAR(191) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `phone` VARCHAR(64) DEFAULT NULL,
  `city` VARCHAR(100) DEFAULT NULL,
  `state` VARCHAR(100) DEFAULT NULL,
  `country` VARCHAR(64) NOT NULL DEFAULT 'India',
  `total_orders` INT(11) NOT NULL DEFAULT 1,
  `total_spent` INT(11) NOT NULL DEFAULT 0,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'INR',
  `last_order_id` VARCHAR(64) DEFAULT NULL,
  `last_order_date` DATETIME DEFAULT NULL,
  `addresses_json` LONGTEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_customer_email_uniq` (`email`),
  KEY `idx_customer_phone_key` (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 4. TABLE: otp_verifications
-- Passwordless authentication & verification codes with expiry
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `otp_verifications` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(191) NOT NULL,
  `name` VARCHAR(191) DEFAULT NULL,
  `otp_code` VARCHAR(10) NOT NULL,
  `magic_token_hash` VARCHAR(128) DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `is_verified` TINYINT(1) NOT NULL DEFAULT 0,
  `ip_address` VARCHAR(64) DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_otp_lookup` (`email`, `otp_code`),
  KEY `idx_otp_expiry` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 5. TABLE: admin_settings
-- Key-value settings store for promo codes, notifications, and metadata
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `admin_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` LONGTEXT NOT NULL,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ------------------------------------------------------------------------------
-- 6. TABLE: newsletter_subscribers
-- Email list for 'STAY IN THE LOOP' private offers & VIP discount delivery
-- ------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `newsletter_subscribers` (
  `id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(191) NOT NULL,
  `status` ENUM('active', 'unsubscribed') NOT NULL DEFAULT 'active',
  `discount_code` VARCHAR(64) DEFAULT 'PLEZZY10',
  `ip_address` VARCHAR(64) DEFAULT NULL,
  `user_agent` TEXT DEFAULT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_subscriber_email` (`email`),
  KEY `idx_subscriber_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed default promo code & brand settings
INSERT INTO `admin_settings` (`setting_key`, `setting_value`) VALUES
('promo_codes', '[{"code":"PLEZZY10","discountPercent":10,"active":true},{"code":"VIP20","discountPercent":20,"active":true}]'),
('store_contact_email', 'support@plezzy.in'),
('discreet_carrier_default', 'BlueDart Discreet Express')
ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`);

SET FOREIGN_KEY_CHECKS = 1;

-- ------------------------------------------------------------------------------
-- SEED DATA: 10 Core Plezzy Product Catalog Editions
-- ------------------------------------------------------------------------------
INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-pebble', 'panty-vibrator', 'Panty Vibrator', 'Wearable wireless remote stimulator with adjustable heart-buckle harness',
  'STANDARD', '30% OFF', 'hands-free remote-controlled wearable pleasure', 'Your little secret, worn close — frosted translucent pink silicone with adjustable black heart-buckle straps and wireless remote.',
  2499, 3499, '$30.00',
  4.9, 348, '/assets/products/panty-vibrator-main.jpg?v=20261221_panty_vibrator_v115',
  '[{"src":"/assets/products/panty-vibrator-main.jpg?v=20261221_panty_vibrator_v115","label":"Wearable Panty Vibrator & Elastic Harness Silhouette"},{"src":"/assets/products/panty-vibrator-wearable.jpg?v=20261221_panty_vibrator_v115","label":"Your Little Secret, Worn Close — Wearable, Adjustable Straps & Hands-Free Fun"},{"src":"/assets/products/panty-vibrator-remote.jpg?v=20261221_panty_vibrator_v115","label":"You Hold The Remote — Wireless Remote, Wearable & USB Charger"},{"src":"/assets/products/panty-vibrator-buckle.jpg?v=20261221_panty_vibrator_v115","label":"Details You''ll Fall For — Signature Heart Buckle Adjuster"},{"src":"/assets/products/panty-vibrator-ergonomic.jpg?v=20261221_panty_vibrator_v115","label":"Your Plus One — Dual-Contour Frosted Silicone Curve"},{"src":"/assets/products/panty-vibrator-controls.jpg?v=20261221_panty_vibrator_v115","label":"Turn Me On — One-Touch Control & Magnetic Charging Contacts"}]', '[{"name":"Blush & Noir","color":"#F46894","desc":"Frosted pink silicone pad with jet-black heart-buckle harness","badge":"Signature"}]', '["STANDARD","HER","HIM","COUPLES"]',
  'Designed as your discreet plus-one anywhere you go, Panty Vibrator pairs a body-hugging dual-contour frosted pink silicone pad with an ultra-soft adjustable black elastic harness and signature heart-shaped buckle. Slip it on under any outfit for secret, hands-free sensations that stay comfortably in place.', 'Hold total control yourself or hand the sleek wireless pebble remote to a partner across the room. Engineered with a recessed one-touch power control, twin magnetic USB charging contacts, whisper-quiet acoustics, and customizable straps.', '[{"title":"Benefits & Hands-Free Ritual","content":"Wearable dual-curve silicone pad nestles effortlessly inside the adjustable harness for targeted hands-free stimulation. Enjoy discreet pleasure solo or hand over the wireless remote for spontaneous partner play."},{"title":"What''s In The Box & Remote Guide","content":"Includes the wearable frosted-pink Panty Vibrator with integrated black adjustable heart-buckle harness straps, wireless pebble remote control, and magnetic USB charging cable. Hold the center button on the pad or remote to power on and cycle modes."},{"title":"Materials, Fit & Charging Specs","content":"Crafted with velvety body-safe frosted silicone over a luminous pink core, paired with breathable stretch elastic and matte black heart-buckle hardware for a custom fit. Recharges cleanly via the 2-pin magnetic USB cable."},{"title":"Stealth Delivery & 1-Year Guarantee","content":"Dispatched in 100% plain, unbranded outer packaging with neutral billing descriptor and zero external markings. Backed by an unconditional 1-year replacement warranty."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `slug` = VALUES(`slug`),
  `name` = VALUES(`name`),
  `subtitle` = VALUES(`subtitle`),
  `category` = VALUES(`category`),
  `role` = VALUES(`role`),
  `tagline` = VALUES(`tagline`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `image` = VALUES(`image`),
  `images_json` = VALUES(`images_json`),
  `shades_json` = VALUES(`shades_json`),
  `categories_json` = VALUES(`categories_json`),
  `desc1` = VALUES(`desc1`),
  `desc2` = VALUES(`desc2`),
  `accordions_json` = VALUES(`accordions_json`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-dual-wand', 'daydream', 'Daydream', 'Frosted silicone body with floating celestial hearts & dual harmonic motors',
  'LUX', '30% OFF', 'dual-point harmonic resonance with floating celestial hearts', 'Translucent frosted silicone body infused with floating celestial hearts and dual harmonic motors.',
  3999, 4999, '$48.00',
  5, 412, '/assets/products/daydream-main.jpg?v=20261226_daydream_v118',
  '[{"src":"/assets/products/daydream-main.jpg?v=20261226_daydream_v118","label":"Daydream Dual Silhouette"},{"src":"/assets/products/daydream-angle.jpg?v=20261226_daydream_v118","label":"Frosted Heart-Infused Contour & Loop Handle"},{"src":"/assets/products/daydream-upright.jpg?v=20261226_daydream_v118","label":"Upright Handheld View"},{"src":"/assets/products/daydream-controls.jpg?v=20261226_daydream_v118","label":"Dual One-Touch Control Buttons"},{"src":"/assets/products/daydream-charging.jpg?v=20261226_daydream_v118","label":"Magnetic Waterproof Charging Contacts"},{"src":"/assets/products/daydream-editorial.jpg?v=20261226_daydream_v118","label":"Framed Editorial View"}]', '[{"name":"celestial frost","color":"#E0DBE8","desc":"frosted lavender with hearts","badge":"signature"},{"name":"amethyst mist","color":"#7B5E8C","desc":"deep violet shimmer","badge":"limited"}]', '["LUX","HER"]',
  'Daydream represents the pinnacle of sculptural intimacy design. Molded from frosted translucent medical silicone and hand-infused with iridescent micro-hearts, it houses dual synchronized acoustic motors that generate deep resonant frequencies across both contact nodes.', 'Features independent multi-speed harmonic wave modes and ergonomic dual-end curvature tailored for both focused acupressure and expansive resonance.', '[{"title":"Benefits & Sensory Ritual","content":"Dual independent resonance motors deliver simultaneous dual-zone acoustic stimulation. Ergonomically balanced to adapt gracefully to body contours."},{"title":"Application & Care","content":"Intuitive dual-button interface enables individual or synchronized control of both resonance points. Wash thoroughly with mild cleanser and store dry."},{"title":"Materials & Engineering Specs","content":"Medical-grade frosted liquid silicone with suspended non-toxic micro-elements. Dual low-frequency core motors (<29dB). Magnetic hermetic fast charge. IPX7 100% waterproof."},{"title":"Stealth Delivery & 1-Year Guarantee","content":"Shipped in discreet matte black eco-conscious packaging with complete confidentiality. Comprehensive 1-year guarantee included."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `slug` = VALUES(`slug`),
  `name` = VALUES(`name`),
  `subtitle` = VALUES(`subtitle`),
  `tagline` = VALUES(`tagline`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `image` = VALUES(`image`),
  `images_json` = VALUES(`images_json`),
  `desc1` = VALUES(`desc1`),
  `accordions_json` = VALUES(`accordions_json`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-elixir', 'bellarina', 'Bellarina', 'Sculpted tulip-petal silicone stimulator with precision flutter core',
  'LUX', 'BEST SELLER', 'tulip-petal targeted resonance & flutter stimulation', 'Sculpted in velvety lavender silicone with graceful twin petals, internal fluttering tip, and flared ballerina collar.',
  1299, 1899, '$16.00',
  4.9, 520, '/assets/products/bellarina-main.jpg?v=20261205_bellarina_v96',
  '[{"src":"/assets/products/bellarina-main.jpg?v=20261207_bellarina_media_v99","label":"Sculpted Tulip Head & Dewdrop Silicone"},{"src":"/assets/products/bellarina-water.jpg?v=20261207_bellarina_media_v99","label":"IPX7 Submersible Waterproof Immersion"},{"src":"/assets/products/bellarina-vid1.gif?v=20261207_bellarina_media_v99","label":"Botanical Elixir Splash & Petal Motion (GIF)"},{"src":"/assets/products/bellarina-full.jpg?v=20261207_bellarina_media_v99","label":"Full Flared Ballerina Silhouette & Control Button"},{"src":"/assets/products/bellarina-glass.jpg?v=20261207_bellarina_media_v99","label":"Studio Glass Stand & Balanced Contour"},{"src":"/assets/products/bellarina-bubbles.jpg?v=20261207_bellarina_bubbles_v100","label":"Floating Studio Silhouette with Iridescent Bubbles"},{"src":"/assets/products/bellarina-detail.jpg?v=20261207_bellarina_media_v99","label":"Precision Twin-Petal Tip & Flutter Core Closeup"},{"type":"video","src":"/assets/products/bellarina-vid2.mp4?v=20261207_bellarina_media_v99","poster":"/assets/products/bellarina-vid2-poster.jpg?v=20261207_bellarina_media_v99","label":"Underwater IPX7 Immersion Showcase (Video)"}]', '[{"name":"lavender mist","color":"#C9BDE8","desc":"soft lilac matte silicone","badge":"signature"}]', '["STANDARD","LUX","HER"]',
  'Bellarina pairs architectural elegance with intimate precision. Crafted from silky body-safe lavender silicone, its open tulip petals cradle a softly oscillating inner tongue while the sculpted ballerina collar offers effortless grip and intuitive control.', 'Engineered with whisper-quiet sonic rhythm modes and a recessed one-touch power key. 100% IPX7 waterproof for bath and shower rituals, with sleek magnetic USB rechargeability.', '[{"title":"Benefits & Sensory Ritual","content":"Softly contoured twin petals hug sensitive curves while the central fluttering node delivers focused, rhythmic stimulation at the touch of a single recessed button."},{"title":"Application & Care","content":"Long-press the recessed power button on the lower handle for 2 seconds to turn on or off; tap gently to cycle through multi-speed wave modes. Wash with warm water and mild toy cleanser after use."},{"title":"Materials & Engineering Specs","content":"100% body-safe hypoallergenic liquid silicone & skin-smooth ABS trim. IPX7 fully waterproof and submersible. Whisper-quiet motor (<30dB) with USB rechargeable battery."},{"title":"Stealth Delivery & 1-Year Guarantee","content":"Shipped in a completely plain unmarked outer parcel with zero brand or product markings and a neutral billing descriptor. Covered by our 1-year replacement guarantee."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `slug` = VALUES(`slug`),
  `name` = VALUES(`name`),
  `subtitle` = VALUES(`subtitle`),
  `category` = VALUES(`category`),
  `role` = VALUES(`role`),
  `tagline` = VALUES(`tagline`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `image` = VALUES(`image`),
  `images_json` = VALUES(`images_json`),
  `shades_json` = VALUES(`shades_json`),
  `categories_json` = VALUES(`categories_json`),
  `desc1` = VALUES(`desc1`),
  `desc2` = VALUES(`desc2`),
  `accordions_json` = VALUES(`accordions_json`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-cherry-wand', 'rose-rush', 'Rose Rush', 'Frosted translucent curved wand with crimson core & velvety glide',
  'LUX', '30% OFF', 'targeted curved stimulation & velvety frosted-silicone depth', 'Curved frosted translucent silicone revealing a vibrant crimson core — sculpted for smooth glide, targeted pressure, and effortless solo or shared rituals.',
  2999, 4299, '$36.00',
  4.9, 289, '/assets/products/rose-rush-main.jpg?v=20261226_rose_rush_v121',
  '[{"src":"/assets/products/rose-rush-main.jpg?v=20261226_rose_rush_v121","label":"Rose Rush — Frosted Translucent Wand with Rose & Petals"},{"src":"/assets/products/rose-rush-hands.jpg?v=20261226_rose_rush_v121","label":"Curved Silhouette & Vivid Crimson Core"},{"src":"/assets/products/rose-rush-rose.jpg?v=20261226_rose_rush_v121","label":"Velvety Contoured Tip & Floral Editorial"},{"src":"/assets/products/rose-rush-glide.jpg?v=20261226_rose_rush_v121","label":"Silky Lube-Ready Translucent Finish"},{"src":"/assets/products/rose-rush-fresh.jpg?v=20261226_rose_rush_v121","label":"Splash-Ready Dewy Silicone Close-Up"},{"src":"/assets/products/rose-rush-angle.jpg?v=20261226_rose_rush_v121","label":"Ergonomic Handheld Curve"}]', '[{"name":"Crimson Frost","color":"#D42A42","desc":"Frosted translucent silicone shell with vivid crimson-rose core","badge":"Signature"}]', '["LUX","HER"]',
  'Meet Rose Rush — a sculpted, gently curved wand wrapped in velvety frosted translucent silicone that reveals a vibrant crimson-rose core inside. Engineered to follow your natural contours effortlessly, its smooth rounded tip glides seamlessly for both broad, soothing pressure and pinpointed stimulation.', 'Pair with water-based lubricant for an ultra-silky, glossy glide. Built with body-safe waterproof silicone and a whisper-quiet motor inside a sleek unibody silhouette, Rose Rush brings effortless, elevated pleasure to solo nights or intimate moments with a partner.', '[{"title":"Benefits & Sensory Ritual","content":"Gently curved ergonomic contour adapts comfortably to body angles for targeted, deep-feeling vibration without hand fatigue."},{"title":"Application & Care","content":"Pair with a generous amount of water-based lubricant for seamless glide. Rinse thoroughly with warm water and mild toy cleanser before and after use; pat completely dry before charging."},{"title":"Materials & Engineering Specs","content":"Frosted translucent body-safe silicone shell over a vivid crimson-rose inner core. Seamless splash-and-shower-ready construction, quiet motor, and rechargeable design."},{"title":"Stealth Delivery & 1-Year Guarantee","content":"Shipped in plain, unbranded discreet packaging with neutral billing. Includes a 1-year replacement guarantee."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `subtitle` = VALUES(`subtitle`),
  `role` = VALUES(`role`),
  `tagline` = VALUES(`tagline`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `price_usd` = VALUES(`price_usd`),
  `image` = VALUES(`image`),
  `images_json` = VALUES(`images_json`),
  `shades_json` = VALUES(`shades_json`),
  `desc1` = VALUES(`desc1`),
  `desc2` = VALUES(`desc2`),
  `accordions_json` = VALUES(`accordions_json`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-velvet-solstice', 'velvet-solstice', 'Velvet Solstice', 'Dual-ended wave sculpture engineered with whisper-quiet low-frequency resonance',
  'LUX', 'NEW LAUNCH', 'dual-ended wave sculpture & whisper-quiet low-frequency resonance', 'Dual-ended wave sculpture engineered with whisper-quiet low-frequency resonance motors.',
  3799, 4999, '$46.00',
  4.8, 194, '/assets/products/custom-1793272920071-velvet-solstice-wand-jpg.jpg',
  '[{"src":"/assets/products/custom-1793272920071-velvet-solstice-wand-jpg.jpg","label":"Front Sculpture"},{"src":"/assets/plezzy_blush_stack.jpg","label":"Studio Detail"}]', '[{"name":"amethyst aura","color":"#8B5CF6","desc":"deep velvety violet","badge":"signature"},{"name":"obsidian noir","color":"#1E1B24","desc":"smoky matte shadow","badge":"core"}]', '["LUX","HER"]',
  'Velvet Solstice is an architectural dual-ended intimacy sculpture engineered for immersive resonance. Cast in medical hypoallergenic liquid silicone, it features calibrated dual core motors with whisper acoustic dampening.', 'Features 10 harmonic frequency curves and hermetic magnetic charging.', '[{"title":"Benefits & Sensory Ritual","content":"Dual-ended acoustic resonance targets both broad contouring and pinpoint acupressure simultaneously."},{"title":"Application & Care","content":"Long press power button for 2 seconds. Clean with warm water and gentle foam cleanser."},{"title":"Materials & Engineering Specs","content":"100% body-safe medical silicone. IPX7 waterproof. Dual motors <28dB. Magnetic USB rapid charging."},{"title":"Stealth Delivery & 1-Year Guarantee","content":"Delivered in plain, unbranded protective packaging. Unconditional 1-year guarantee."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `image` = VALUES(`image`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-rose-petal', 'rose-petal-touch', 'Rose Petal Touch', 'Ergonomic ribbed contouring with 10 calibrated wave rhythms for external stimulation',
  'LUX', 'NEW LAUNCH', 'ribbed wave contouring & pinpoint acoustic release', 'Ergonomic ribbed contouring with 10 calibrated wave rhythms for gentle external stimulation.',
  2899, 3899, '$35.00',
  4.9, 165, '/assets/PLEZZY_Rose_Petal_Front_Controls_View.png',
  '[{"src":"/assets/PLEZZY_Rose_Petal_Front_Controls_View.png","label":"Front Controls View"},{"src":"/assets/products/pocket-pebble-macro.jpg","label":"Silicone Texture"}]', '[{"name":"blush petal","color":"#F472B6","desc":"soft rose petal","badge":"signature"}]', '["LUX","HER"]',
  'The Rose Petal Touch combines delicate ribbed wave ridges with deeply penetrating sonic resonance. Sculpted to cup natural body curves with zero pinch.', 'IPX7 waterproof and submersible for bath and shower sensory rituals.', '[{"title":"Benefits & Sensory Ritual","content":"Ribbed contact surfaces amplify tactile sensations while gentle acoustic motors preserve sensitivity."},{"title":"Application & Care","content":"Simple one-touch cycle through 10 calibrated rhythm curves. Store dry."},{"title":"Materials & Specs","content":"100% hypoallergenic silicone unibody. Magnetic rapid dock. Submersible seal."},{"title":"Stealth Delivery","content":"100% plain packaging with no external branding."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `image` = VALUES(`image`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-suede-pouch', 'suede-travel-pouch', 'Suede Travel Pouch', 'Ultra-soft antimicrobial vegan suede pouch with hidden zip for confidential travel',
  'STANDARD', 'ESSENTIAL', 'antimicrobial discreet protection & confidential storage', 'Ultra-soft antimicrobial vegan suede pouch with hidden zip for confidential travel.',
  899, 1299, '$12.00',
  5, 210, '/assets/photoshoot-pouch-discrete.jpg',
  '[{"src":"/assets/photoshoot-pouch-discrete.jpg","label":"Discrete Pouch Portrait"},{"src":"/assets/lifestyle-flatlay.jpg","label":"Lifestyle Flatlay"}]', '[{"name":"burgundy suede","color":"#4A0E17","desc":"deep wine velvet","badge":"signature"},{"name":"matte obsidian","color":"#1A1A1A","desc":"discreet black","badge":"core"}]', '["STANDARD","HIM","HER"]',
  'Crafted from double-brushed antimicrobial vegan suede to protect your Plezzy wellness instruments from dust, lint, and curious eyes.', 'Features an acoustic dampening inner lining and hidden silent-glide zipper.', '[{"title":"Protection & Care","content":"Dustproof, water-resistant exterior. Hand wash cold and line dry."},{"title":"Discreet Travel","content":"Looks like a luxury cosmetic or sunglasses case. Zero logos on outer faces."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `image` = VALUES(`image`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-ritual-set', 'booty-call', 'Booty Call', 'Sculpted rose-base body-safe silicone plug with zero-friction glide',
  'STANDARD', 'SAVE 35%', 'rose-base tapered body-safe silicone contour', 'Soft, smooth, made for you — sculpted with a rose-shaped flared base and silky silicone for effortless, zero-friction glide.',
  3999, 5499, '$49.00',
  5, 142, '/assets/products/booty-call-main.jpg?v=20261218_booty_call_v103',
  '[{"src":"/assets/products/booty-call-main.jpg?v=20261218_booty_call_v103","label":"Sculpted Crimson Rose-Base Silicone Profile"},{"src":"/assets/products/booty-call-features.jpg?v=20261218_booty_call_v103","label":"Body-Safe, Beginner-Friendly & Easy-Clean Highlights"},{"src":"/assets/products/booty-call-vid8.gif?v=20261218_booty_call_v103","label":"Velvety Whipped-Cream & Elixir Ritual (GIF)"},{"src":"/assets/products/booty-call-sizes.jpg?v=20261218_booty_call_v103","label":"Size Comparison — Booty Call (Mini) & Booty Call"},{"src":"/assets/products/booty-call-gel.jpg?v=20261218_booty_call_v103","label":"Lube-Friendly Zero-Friction Gel Glide"},{"src":"/assets/products/booty-call-glide.jpg?v=20261218_booty_call_v103","label":"Made to Glide — Silky Silicone, Zero Friction"},{"src":"/assets/products/booty-call-cream.jpg?v=20261218_booty_call_v103","label":"Silky Matte Finish & Tapered Contour"},{"src":"/assets/products/booty-call-base.jpg?v=20261218_booty_call_v103","label":"Treat Yourself — Flared Rose-Shaped Base"},{"src":"/assets/products/booty-call-rose.jpg?v=20261218_booty_call_v103","label":"Love Is Rose — Sculpted Petal Base Closeup"}]', '[{"name":"Crimson Rose (Standard)","color":"#C90B1A","desc":"Booty Call regular flared rose-base edition","badge":"Signature"},{"name":"Crimson Rose (Mini)","color":"#E01E37","desc":"Booty Call (Mini) beginner-friendly petite edition","badge":"Beginner Friendly"}]', '["ALL","STANDARD","LUX","HER","HIM","COUPLES"]',
  'Bloom where it feels right with Booty Call — crafted from velvety, body-safe matte crimson silicone with a sculpted rose-shaped flared base and smoothly tapered contour for comfortable, zero-friction glide.', 'Designed to be beginner-friendly and effortlessly lube-compatible, Booty Call is available in both Mini and Standard silhouettes and rinses clean in seconds.', '[{"title":"Design & Zero-Friction Glide","content":"Silky body-safe silicone adapts smoothly to body warmth for minimal friction, while the gradually tapered tip and slender neck provide gentle comfort for beginners and experienced users alike."},{"title":"Rose-Shaped Flared Base","content":"Sculpted into an intricate multi-petal rose, the wide flared base stays securely positioned for comfortable wear and effortless retrieval."},{"title":"Sizes, Lube Pairing & Easy Care","content":"Available in Booty Call (Mini) and Standard Booty Call sizing. Pair generously with water-based lubricant (lube friendly; avoid silicone-based lubricants to protect the velvety surface). Clean with warm water and mild soap after each use."},{"title":"Stealth Delivery & Quality Guarantee","content":"Shipped in a 100% plain, unbranded outer parcel with a neutral billing descriptor and zero external product labels."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `slug` = VALUES(`slug`),
  `name` = VALUES(`name`),
  `subtitle` = VALUES(`subtitle`),
  `category` = VALUES(`category`),
  `badge` = VALUES(`badge`),
  `role` = VALUES(`role`),
  `tagline` = VALUES(`tagline`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `price_usd` = VALUES(`price_usd`),
  `rating` = VALUES(`rating`),
  `reviews_count` = VALUES(`reviews_count`),
  `image` = VALUES(`image`),
  `images_json` = VALUES(`images_json`),
  `shades_json` = VALUES(`shades_json`),
  `categories_json` = VALUES(`categories_json`),
  `desc1` = VALUES(`desc1`),
  `desc2` = VALUES(`desc2`),
  `accordions_json` = VALUES(`accordions_json`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-lovers-suite', 'the-lovers-suite', 'The Lovers Suite', 'The ultimate couples gift box: Daydream, Rose Rush & botanical elixir',
  'LUX', 'LIMITED EDITION', 'luxury couples dual-resonance intimate box set', 'The ultimate couples gift box: Daydream, Rose Rush & botanical elixir in keepsake box.',
  6999, 9999, '$85.00',
  5, 88, '/assets/plezzy_blush_stack.jpg',
  '[{"src":"/assets/plezzy_blush_stack.jpg","label":"Luxury Gift Suite"},{"src":"/assets/products/daydream-main.jpg?v=20261226_daydream_v118","label":"Daydream"},{"src":"/assets/products/rose-rush-main.jpg?v=20261226_rose_rush_v121","label":"Rose Rush"}]', '[{"name":"midnight luxury suite","color":"#B82E3E","desc":"carmine & amethyst","badge":"limited"}]', '["LUX","HER","HIM","LUBES"]',
  'The premier couples collection featuring both signature wands: Daydream with translucent heart inclusions, Rose Rush with targeted flex-tip resonance, and full-size Banana Espresso elixir.', 'Presented in an embossed magnetic-closure keepsake box.', '[{"title":"Suite Contents","content":"1x Daydream dual wand, 1x Rose Rush precision wand, 1x Banana Espresso elixir (100ml), 2x Magnetic fast-chargers, 2x Travel pouches."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `subtitle` = VALUES(`subtitle`),
  `tagline` = VALUES(`tagline`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `image` = VALUES(`image`),
  `images_json` = VALUES(`images_json`),
  `desc1` = VALUES(`desc1`),
  `accordions_json` = VALUES(`accordions_json`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-cards-guide', 'midnight-play-sensory-cards', 'Extremely Naughty Cards', 'Intimate conversation cards & sensory game prompts to elevate touch and connection',
  'STANDARD', 'NEW LAUNCH', 'kinky card game & intimate sensory play prompt deck', 'Intimate conversation cards & sensory game prompts to elevate touch and connection.',
  499, 799, '$7.00',
  4.9, 318, '/assets/plezzy-energy-journal-banner.png',
  '[{"src":"/assets/plezzy-energy-journal-banner.png","label":"Deck Box & Artwork"}]', '[{"name":"standard deck","color":"#E85A71","desc":"52 curated cards","badge":"core"}]', '["STANDARD","HIM","HER"]',
  '52 beautifully designed intimacy prompts, tactile challenges, and deep conversation starters designed to unlock fantasy, vulnerability, and playful passion between partners.', 'Features 3 progressive levels of play: Warm Touch, Deep Truth, and Midnight Play.', '[{"title":"Game Structure","content":"52 cards printed on linen-finish 350gsm cardstock with hot-stamped gold foil accents."},{"title":"Stealth Delivery","content":"Discreet packaging with neutral external shipping labels."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `name` = VALUES(`name`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `image` = VALUES(`image`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-cloud-nine', 'cloud-nine', 'Cloud Nine', 'Sculpted pearl-white curved wand with rippled contour tip & chrome base',
  'STANDARD', 'NEW LAUNCH', 'ergonomic curved silicone wand with rippled precision tip', 'Feather-light curved matte white silicone finished with sculpted contour ridges, effortless one-touch control, and a gleaming chrome base.',
  1799, 2499, '$22.00',
  4.9, 124, '/assets/products/cloud-nine-main.jpg?v=20261226_cloud_nine_v119',
  '[{"src":"/assets/products/cloud-nine-main.jpg?v=20261226_cloud_nine_v119","label":"Cloud Nine — Sculpted Pearl-White Curved Wand"},{"src":"/assets/products/cloud-nine-vertical.jpg?v=20261226_cloud_nine_v119","label":"Full Silhouette & Rippled Contour Tip"},{"src":"/assets/products/cloud-nine-angle.jpg?v=20261226_cloud_nine_v119","label":"Ergonomic Curved Neck & Tapered Handle"},{"src":"/assets/products/cloud-nine-profile.jpg?v=20261226_cloud_nine_v119","label":"Side Profile & Mirror-Chrome Base Collar"},{"src":"/assets/products/cloud-nine-control.jpg?v=20261226_cloud_nine_v119","label":"Effortless One-Touch Power & Mode Control"},{"src":"/assets/products/cloud-nine-charging.jpg?v=20261226_cloud_nine_v119","label":"Tactile Button, Chrome Trim & Recessed Charging Port"}]', '[{"name":"Pearl Cloud","color":"#F3F1ED","desc":"Matte ivory-white silicone with polished chrome base trim","badge":"Signature"}]', '["STANDARD","HER"]',
  'Meet Cloud Nine — an effortlessly sleek, gently curved wand crafted from velvety matte pearl-white silicone with a sculpted, rippled contour tip. Designed to feel balanced and intuitive in hand, its slender neck tapers into a comfortable rounded handle accented with a gleaming mirror-chrome base collar.', 'Keep things delightfully simple with a single raised one-touch button to power on and glide through multiple whisper-quiet intensity patterns. Splash-ready, body-safe, and rechargeable via its discreet base port, Cloud Nine elevates everyday solo or shared rituals without the clutter.', '[{"title":"Benefits & Sensory Ritual","content":"Gently angled head with concentric sculpted ridges focuses smooth, deep-feeling vibration right where you want it. Tapered ergonomic handle stays easy to grip and maneuver throughout your ritual."},{"title":"Application & Care","content":"Press and hold the raised power button to turn on or off, and tap to cycle through rhythmic vibration modes. Rinse gently with warm water and mild toy cleanser before and after use; pat completely dry before recharging."},{"title":"Materials & Engineering Specs","content":"Soft-touch matte body-safe silicone finish with polished chrome-tone base trim. Intuitive single-button control, quiet low-hum motor, water-resistant construction, and rechargeable discreet bottom charging port."},{"title":"Stealth Delivery & 1-Year Guarantee","content":"Shipped in plain, unbranded discreet packaging with neutral billing. Includes a 1-year replacement guarantee."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `slug` = VALUES(`slug`),
  `name` = VALUES(`name`),
  `subtitle` = VALUES(`subtitle`),
  `category` = VALUES(`category`),
  `badge` = VALUES(`badge`),
  `role` = VALUES(`role`),
  `tagline` = VALUES(`tagline`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `price_usd` = VALUES(`price_usd`),
  `rating` = VALUES(`rating`),
  `reviews_count` = VALUES(`reviews_count`),
  `image` = VALUES(`image`),
  `images_json` = VALUES(`images_json`),
  `shades_json` = VALUES(`shades_json`),
  `categories_json` = VALUES(`categories_json`),
  `desc1` = VALUES(`desc1`),
  `desc2` = VALUES(`desc2`),
  `accordions_json` = VALUES(`accordions_json`),
  `availability` = VALUES(`availability`);

INSERT INTO `products` (
  `id`, `slug`, `name`, `subtitle`, `category`, `badge`, `role`, `tagline`,
  `price_inr`, `original_inr`, `price_usd`, `rating`, `reviews_count`, `image`,
  `images_json`, `shades_json`, `categories_json`, `desc1`, `desc2`, `accordions_json`, `availability`
) VALUES (
  'plz-pompom', 'pompom', 'PomPom', 'Plush candy-pink faux-fur bunny tail vibrating plug with ribbed matte silicone',
  'STANDARD', 'NEW LAUNCH', 'vibrating faux-fur bunny tail plug for playful backdoor stimulation', 'Ultra-fluffy pastel pink bunny tail paired with a matte black ribbed silicone vibrating plug and flared comfort base.',
  1699, 2399, '$20.00',
  4.9, 96, '/assets/products/pompom-main.jpg?v=20261226_pompom_v120',
  '[{"src":"/assets/products/pompom-main.jpg?v=20261226_pompom_v120","label":"PomPom — Plush Pink Bunny Tail & Matte Black Silicone Plug"},{"src":"/assets/products/pompom-upright.jpg?v=20261226_pompom_v120","label":"Upright Silhouette & Fluffy Faux-Fur Puff"},{"src":"/assets/products/pompom-palm.jpg?v=20261226_pompom_v120","label":"Ribbed Tapered Tip & Flared Comfort Base"},{"src":"/assets/products/pompom-scale.jpg?v=20261226_pompom_v120","label":"In-Hand Size Scale Reference"},{"src":"/assets/products/pompom-control.jpg?v=20261226_pompom_v120","label":"Discreet One-Touch Power Button on Base Collar"},{"src":"/assets/products/pompom-hanging.jpg?v=20261226_pompom_v120","label":"Lightweight Tail Grip & Contoured Profile"},{"src":"/assets/products/pompom-lube.jpg?v=20261226_pompom_v120","label":"Lube-Ready Matte Silicone Finish"}]', '[{"name":"Candy Pink & Noir","color":"#F39AC1","desc":"Plush pastel pink faux-fur tail with matte obsidian-black silicone","badge":"Signature"}]', '["STANDARD","HER","HIM","COUPLES"]',
  'Playful, plush, and unapologetically bold — PomPom pairs an irresistibly fluffy candy-pink faux-fur bunny tail with a silky matte-black silicone vibrating plug. Sculpted with a tapered, gently ribbed tip for smooth entry, a slender comfort neck, and a wide flared base for confident wear.', 'Activated with a discreet one-touch power button tucked into the matte base collar, PomPom delivers quiet, customizable vibrations to elevate solo nights, dress-up, or partner play. Pair generously with water-based lubricant for effortless glide.', '[{"title":"Benefits & Sensory Ritual","content":"Tapered ribbed silhouette and slim ergonomic neck support comfortable, steady wear, while the soft faux-fur tail adds playful visual and tactile charm for couples or solo play."},{"title":"Application & Care","content":"Always apply plenty of water-based lubricant before use. Press and hold the recessed button on the base collar to power on/off, and tap to cycle through vibration modes. Clean the silicone plug with warm water and mild toy cleanser; avoid soaking the faux-fur tail (spot-clean gently and air-dry completely)."},{"title":"Materials & Engineering Specs","content":"Soft-touch matte black body-safe silicone plug with flared safety base, paired with an ultra-soft pastel pink faux-fur pom-pom tail. Discreet single-button base control and quiet rechargeable motor."},{"title":"Stealth Delivery & 1-Year Guarantee","content":"Shipped in plain, unbranded discreet packaging with neutral billing. Includes a 1-year replacement guarantee."}]',
  'in_stock'
) ON DUPLICATE KEY UPDATE
  `slug` = VALUES(`slug`),
  `name` = VALUES(`name`),
  `subtitle` = VALUES(`subtitle`),
  `category` = VALUES(`category`),
  `badge` = VALUES(`badge`),
  `role` = VALUES(`role`),
  `tagline` = VALUES(`tagline`),
  `price_inr` = VALUES(`price_inr`),
  `original_inr` = VALUES(`original_inr`),
  `price_usd` = VALUES(`price_usd`),
  `rating` = VALUES(`rating`),
  `reviews_count` = VALUES(`reviews_count`),
  `image` = VALUES(`image`),
  `images_json` = VALUES(`images_json`),
  `shades_json` = VALUES(`shades_json`),
  `categories_json` = VALUES(`categories_json`),
  `desc1` = VALUES(`desc1`),
  `desc2` = VALUES(`desc2`),
  `accordions_json` = VALUES(`accordions_json`),
  `availability` = VALUES(`availability`);
