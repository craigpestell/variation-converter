import { Button, Notice } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * The one request for a WordPress.org review. onSeen runs when it is on screen, which may be after some scrolling;
 * the server does not send it again after that. Closing it in any way, the link included, is the end of it.
 */
export default function ReviewRequest( { text, url, onSeen, onClose } ) {
	const ref = useRef();
	useEffect( () => {
		const observer = new window.IntersectionObserver(
			( entries ) => {
				if ( entries.some( ( entry ) => entry.isIntersecting ) ) {
					observer.disconnect();
					onSeen();
				}
			},
			{ threshold: 1 }
		);
		observer.observe( ref.current );
		return () => observer.disconnect();
	}, [ onSeen ] );
	return (
		<Notice
			className="varconv-notice varconv-review-request"
			status="info"
			politeness="polite"
			onRemove={ onClose }
			spokenMessage={ text }
		>
			<p>{ text }</p>
			<div className="varconv-review-request__actions" ref={ ref }>
				<Button
					variant="secondary"
					size="compact"
					href={ url }
					target="_blank"
					rel="noopener noreferrer"
					onClick={ onClose }
				>
					{ __(
						'Leave a review',
						'variation-converter-for-woocommerce'
					) }
					<span className="screen-reader-text">
						{ __(
							'(opens in a new tab)',
							'variation-converter-for-woocommerce'
						) }
					</span>
				</Button>
				<Button variant="tertiary" size="compact" onClick={ onClose }>
					{ __( 'No thanks', 'variation-converter-for-woocommerce' ) }
				</Button>
			</div>
		</Notice>
	);
}
