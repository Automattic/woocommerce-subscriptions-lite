/**
 * Settings entry point for WooCommerce Subscriptions Lite.
 */

import { createRoot } from '@wordpress/element';
import { SettingsApp } from './settings/app';
import './style.scss';

const settings = document.getElementById( 'wc-subscriptions-lite-settings' );
if ( settings ) {
	createRoot( settings ).render( <SettingsApp /> );
}
