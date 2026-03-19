# WC-Auto-Draft-Out-of-Stock
Automatically switch WooCommerce products between Publish and Draft based on stock status, including full variable product support.
# Kabbo WC Auto Draft Out of Stock

Automatically manage WooCommerce product visibility based on stock status.

This plugin switches products to **Draft** when out of stock and restores them to **Publish** when back in stock or on backorder. It fully supports both **simple and variable products**.

---

## 🚀 Features

- Auto set product to **Draft** when out of stock
- Auto set product to **Publish** when in stock or on backorder
- Full support for **variable products**
- Sync parent product based on variation stock
- Prevent recursion loops (safe updates)
- Background batch sync after activation
- Lightweight and performance-safe

---

## 🧠 How It Works

### Simple Products
- `outofstock` → Draft
- `instock` / `onbackorder` → Publish

### Variable Products
- If **ANY variation is in stock or on backorder** → Parent = Publish  
- If **ALL variations are out of stock** → Parent = Draft  

---

## ⚙️ Hooks Used

- `woocommerce_product_set_stock_status`
- `woocommerce_variation_set_stock_status`
- `save_post_product`

These ensure real-time updates and fallback safety.

---

## 🔄 Automatic Sync on Activation

After activation, the plugin runs a background sync:

- Processes products in batches (40 per request)
- Updates existing products to correct status
- Prevents memory overload

---

## 📦 Installation

1. Upload plugin to:
