<?php
/** Tests without WordPress and without network: php tests/run.php */
error_reporting( E_ALL );
set_error_handler(
	function ( $no, $message, $file, $line ) {
		throw new ErrorException( $message, 0, $no, $file, $line );
	}
);
define( 'ABSPATH', __DIR__ . '/' );
function __( $text ) {
	return $text; }
function apply_filters( $name, $value ) {
	return $value; }

$root = dirname( __DIR__ );
foreach ( array( 'class-status', 'class-courier', 'couriers/class-boxnow', 'couriers/class-speedy', 'couriers/class-pigeon', 'couriers/class-sameday', 'class-chat-text' ) as $file ) {
	require $root . "/includes/$file.php";
}
use ShopDesk\{Boxnow, ChatText, Courier, Pigeon, Sameday, Speedy, Status};

$checks = 0;
function same( $want, $got, $what ) {
	++$GLOBALS['checks'];
	if ( $want !== $got ) {
		echo "FAIL $what\n  want: " . var_export( $want, true ) . "\n  got:  " . var_export( $got, true ) . "\n";
		exit( 1 );
	}
}

// Phones. The numbers are invented.
foreach ( array(
	'0880 000 001'       => '+359880000001',
	'+359 880 000 001'   => '+359880000001',
	'00359880000001'     => '+359880000001',
	'359 0880 000 001'   => '+359880000001',
	'880000001'          => '+359880000001',
	'02 000 0001'        => '+35920000001',
	'+44 20 7946 0958'   => '+442079460958',
	'12345'              => '',
	'+359 12'            => '',
	''                   => '',
) as $in => $out ) {
	same( $out, Courier::phone( (string) $in ), "phone $in" );
}

// BOX NOW.
$box = function ( $state, array $types = array() ) {
	return Boxnow::read(
		array(
			'state'  => $state,
			'events' => array_map(
				function ( $type ) {
					return array( 'type' => $type, 'createTime' => '2026-01-01T10:00:00Z' ); },
				$types
			),
		)
	)['state'];
};
same( Status::CREATED, $box( 'new' ), 'box new' );
same( Status::WAITING, $box( 'final-destination', array( 'new', 'final-destination' ) ), 'box waiting' );
same( Status::DELIVERED, $box( 'delivered', array( 'final-destination', 'delivered' ) ), 'box delivered' );
same( Status::EXPIRED, $box( 'expired', array( 'final-destination', 'expired' ) ), 'box expired' );
same( Status::RETURNING, $box( 'in-depot', array( 'expired', 'in-depot' ) ), 'box going back' );
same( Status::RETURNED, $box( 'delivered', array( 'expired', 'final-destination', 'delivered' ) ), 'box taken by the sender' );
same( Status::MOVING, $box( 'something-new' ), 'box unknown state' );

// Speedy.
$speedy = function ( array $texts ) {
	return Speedy::read(
		array_map(
			function ( $text ) {
				return is_array( $text ) ? array( 'operationCode' => $text[0], 'description' => $text[1] ) : array( 'description' => $text ); },
			$texts
		)
	)['state'];
};
same( Status::CREATED, $speedy( array( 'Получена информация за пратка' ) ), 'speedy label only' );
same( Status::MOVING, $speedy( array( 'Получена информация за пратка', 'Приета в офис' ) ), 'speedy moving' );
same( Status::WAITING, $speedy( array( 'Приета', 'Очаква получаване' ) ), 'speedy waiting' );
same( Status::WAITING, $speedy( array( 'Получена информация за пратка', array( 39, 'Приемане от подател' ), array( 1, 'Пристигане в офис' ), array( 134, 'Подготовка за предаване на клиент в офис' ), array( 1134, 'Изпратено известие за пратка в офис/автомат' ) ) ), 'speedy in the office' );
same( Status::DELIVERED, $speedy( array( 'Приета', array( -14, 'Доставена' ) ) ), 'speedy delivered' );
same( Status::DELIVERED, $speedy( array( 'Приета', 'Отказ от преглед', array( -14, 'Доставена' ) ) ), 'speedy no inspection is not a refusal' );
same( Status::REFUSED, $speedy( array( 'Приета', 'Oтказване' ) ), 'speedy refused, Latin O' );
same( Status::RETURNING, $speedy( array( 'Отказ', array( 111, 'Връщане към подателя' ), 'Очаква получаване' ) ), 'speedy waits for the sender' );
same( Status::RETURNED, $speedy( array( array( 111, 'Връщане към подателя' ), array( 124, 'Предаване обратно на подател' ) ) ), 'speedy returned' );

// Pigeon.
$pigeon = function ( array $codes ) {
	return Pigeon::read(
		array(
			'tracking' => array_map(
				function ( $code ) {
					return array( 'status_code' => $code ); },
				$codes
			),
		)
	)['state'];
};
same( Status::CREATED, $pigeon( array( 'shipment_created' ) ), 'pigeon created' );
same( Status::WAITING, $pigeon( array( 'shipment_created', 'delivered_to_locker' ) ), 'pigeon in the locker is not delivered' );
same( Status::DELIVERED, $pigeon( array( 'delivered_to_office', 'shipment_delivered_to_recipient' ) ), 'pigeon delivered' );
same( Status::RETURNED, $pigeon( array( 'being_returned', 'returned_to_sender' ) ), 'pigeon returned' );
same( Status::RETURNING, $pigeon( array( 'shipment_returning_to_sender' ) ), 'pigeon returning' );
same( Status::REFUSED, $pigeon( array( 'refused_by_recipient' ) ), 'pigeon refused' );
same( Status::DELIVERED, Pigeon::read( array( 'status_code' => 'delivered' ) )['state'], 'pigeon without history' );

// Sameday: the events may come in any order.
$sameday = function ( array $events ) {
	$list = array();
	foreach ( $events as $i => $event ) {
		$list[] = array( 'statusId' => $event[0], 'status' => $event[1], 'statusDate' => '2026-01-0' . ( $i + 1 ) . 'T10:00:00+0200' );
	}
	return Sameday::read( array_reverse( $list ) )['state'];
};
same( Status::CREATED, $sameday( array( array( 1, 'Създадена товарителница' ) ) ), 'sameday created' );
same( Status::MOVING, $sameday( array( array( 1, 'Създадена товарителница' ), array( 33, 'Скоро ще бъде доставена' ) ) ), 'sameday soon is not delivered' );
same( Status::DELIVERED, $sameday( array( array( 78, 'Заредена в OOH' ), array( 9, 'Доставена' ) ) ), 'sameday delivered' );
same( Status::RETURNED, $sameday( array( array( 79, 'Срокът за съхранение е изтекъл' ), array( 93, 'В процес на връщане към подател' ), array( 7, 'В склад' ), array( 16, 'Върната на подател' ) ) ), 'sameday returned' );

// Chats.
$chat = ChatText::read( "Здравейте, искам 2 броя\nИме: Мария Примерова\nтел. 0880 000 001\nmaria@example.com\nгр. Пловдив, ул. Примерна 5" );
same( 'Мария Примерова', $chat['name'], 'chat name' );
same( '+359880000001', $chat['phone'], 'chat phone' );
same( 'maria@example.com', $chat['email'], 'chat e-mail' );
same( true, false !== strpos( $chat['rest'], 'Примерна 5' ) && false !== strpos( $chat['rest'], '2 броя' ), 'chat keeps the rest' );
same( array( 'name' => '', 'phone' => '', 'email' => '', 'rest' => 'колко струва?' ), ChatText::read( 'колко струва?' ), 'chat question' );
same( '', ChatText::read( 'номер 5201234567890123 на касова бележка' )['phone'], 'long number is not a phone' );

// Every text has a Bulgarian translation, with the same placeholders.
$bg    = ( require $root . '/languages/shop-desk-bg_BG.l10n.php' )['messages'];
$texts = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	preg_match_all( "/(?:__|_e)\(\s*'((?:[^'\\\\]|\\\\.)*)',\s*'shop-desk'/", file_get_contents( $file ), $m );
	foreach ( $m[1] as $text ) {
		$texts[ stripslashes( $text ) ] = true;
	}
}
same( array(), array_keys( array_diff_key( $texts, $bg ) ), 'texts without translation' );
same( array(), array_keys( array_diff_key( $bg, $texts ) ), 'translations without a text' );
foreach ( $bg as $en => $text ) {
	preg_match_all( '/%(\d\$)?s/', $en, $a );
	preg_match_all( '/%(\d\$)?s/', $text, $b );
	same( $a[0], $b[0], "placeholders in: $en" );
}
echo "OK: $checks checks\n";
