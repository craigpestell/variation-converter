<?php
/** Offline checks for Rename a value (includes/rename-value.php): php tests/test-rename-value.php */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../includes/rename-value.php';

function expect( $actual, $expected, string $what ): void {
	if ( $actual !== $expected ) {
		throw new RuntimeException( $what . ': ' . json_encode( array( 'expected' => $expected, 'actual' => $actual ), JSON_UNESCAPED_SLASHES ) );
	}
}

$options = array( 'Sea Salt', 'Cedar', '250' );
expect( varconv_rename_problem( 'Sea Salt', 'Ocean', $options, $options ), '', 'a new value' );
expect( varconv_rename_problem( 'Cedar', 'cedar', $options, $options ), '', 'a change of case' );
expect( varconv_rename_problem( 'Pine', 'Oak', $options, $options ), '"Pine" is not one of the saved values. Save the attributes and try again.', 'not a value' );
expect( varconv_rename_problem( 'Cedar', '', $options, $options ), 'Type the new value.', 'empty' );
expect( varconv_rename_problem( 'Cedar', 'A | B', $options, $options ), 'A value cannot contain "|", which separates the values.', 'a separator' );
expect( varconv_rename_problem( 'Cedar', 'sea salt', $options, $options ), '"Sea Salt" is already a value of this attribute.', 'another value' );
expect( varconv_rename_problem( 'Cedar', 'Oak', $options, array( 'Oak' ) ), '"Oak" is already a value of this attribute.', 'a value only a variation has' );

$slug = static fn( $s ) => str_replace( ' ', '-', strtolower( $s ) );
$old  = varconv_renamed_add( array(), 'Sea Salt', 'Ocean', $slug );
expect( $old, array( 'sea-salt' => 'Ocean' ), 'first rename' );
$old = varconv_renamed_add( $old, 'Ocean', 'Coast', $slug );
expect( $old, array( 'sea-salt' => 'Coast', 'ocean' => 'Coast' ), 'renamed again: both lead to the current value' );
$old = varconv_renamed_add( $old, 'Coast', 'Sea Salt', $slug );
expect( $old, array( 'ocean' => 'Sea Salt', 'coast' => 'Sea Salt' ), 'renamed back: the first value is live again' );
expect( varconv_renamed_add( array(), 'cedar', 'Cedar', $slug ), array(), 'a change of case leaves nothing to redirect' );

echo "Rename a value tests passed.\n";
