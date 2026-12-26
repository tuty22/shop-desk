# Contributing

Bug reports, new couriers, translations and small pull requests are welcome.

- Never paste API keys, real parcel numbers or real customers' data into an issue or a test.
- Add a check for every change in behaviour.
- Two rules do not change: a person confirms every parcel, and an unclear answer is never repeated automatically.

## Tests

`php tests/run.php` needs only PHP. It checks how courier answers, phones and chats are read, and that every text is translated.

`tests/integration.php` runs inside an **empty** test site with WooCommerce. It makes products and orders, so never run it in a real shop. Every courier answer in it is a fake:

```
wp eval-file wp-content/plugins/shop-desk/tests/integration.php
```
