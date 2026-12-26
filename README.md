# Shop Desk

One screen for a small WooCommerce shop in Bulgaria. It shows website orders, orders agreed in Facebook and Instagram chats, and the parcels sent with local couriers.

> Early version (0.1.0). It is tested in an empty shop with fake courier answers, not yet with real parcels. Try it on a test site first and check your first real labels carefully.

## What it does

**Orders**

- Lists what is to be shipped, what is with a courier, what needs attention, what was delivered and what came back.
- Shows whether an order came from the website, Facebook, Instagram or the phone.
- Turns a chat into a normal WooCommerce order. You paste the customer's message, the plugin finds the name, phone and e-mail, and you check them and choose the products.

**Couriers**

| Courier | Make a parcel | Print the label | Cancel | Follow |
| --- | --- | --- | --- | --- |
| BOX NOW | lockers | yes | yes | yes, without keys |
| Speedy | offices and addresses | yes | yes | yes |
| Pigeon Express | offices and lockers | yes | yes | yes |
| Sameday | no | no | no | yes |

You need your own contract and API keys for each courier. This project is not connected with any of them.

- All couriers share one set of states, so "waiting for the customer" means the same everywhere.
- Parcels are made as one small box: the smallest compartment at BOX NOW, 20 × 20 × 10 cm at Pigeon Express.
- Parcels are checked every hour. You can also add a parcel number that was made somewhere else.

## Why it is careful

- A parcel is made only when a person presses the button and confirms.
- An order can have only one parcel at a time, even after a double click.
- If the courier gives no clear answer, the order is marked and locked. The plugin never asks again by itself, because that can make a second paid parcel.
- Cash on delivery can never be more than the order, and refunds are taken off.
- The plugin never changes the status of an order because of what a courier says.

## What it does not do yet

- It does not read Facebook or Instagram messages by itself. You paste them.
- It does not publish posts or send products to Google Merchant Center.
- It does not compare the money paid out by the couriers with the orders.
- It does not let the customer choose a locker or an office at the checkout.

## Installation

You need WordPress 6.5, WooCommerce 8.2 and PHP 7.4 or newer. The shop's currency must be euro.

1. Copy this folder to `wp-content/plugins/shop-desk` and activate the plugin.
2. Open **WooCommerce → Shop Desk → Couriers** and add your keys.
3. Open an order in **To ship** and make its parcel.

Keys can also live in `wp-config.php`, outside the database:

```php
define( 'SHOP_DESK_BOXNOW_CLIENT_SECRET', '...' );
define( 'SHOP_DESK_SPEEDY_PASSWORD', '...' );
```

WordPress runs scheduled tasks only when the site has visitors. On a quiet site, set up a real cron job.

## Data

- The recipient's name, phone, e-mail and address go to the courier you choose, and only when you make a parcel.
- The pasted chat is read on your own site by simple rules. What you leave in the note is saved in the order.
- There is no tracking, and nothing is sent to the authors of the plugin.

## For developers

Add your own courier by extending `ShopDesk\Courier`:

```php
add_filter( 'shop_desk_couriers', function ( $couriers ) {
	$couriers[] = new My_Courier();
	return $couriers;
} );
```

- `shop_desk_parcel_defaults`: fill in the office or locker chosen in your checkout.
- `shop_desk_parcel_changed`: runs when a parcel gets a new state.
- `shop_desk_capability`: who can use the screen (`manage_woocommerce` by default).

The screen is in English and Bulgarian. See [CONTRIBUTING.md](CONTRIBUTING.md) for the tests.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
