import ReviewRequest from './ReviewRequest';

export default {
	title: 'Page/ReviewRequest',
	component: ReviewRequest,
};

export const Default = {
	args: {
		text: 'You have converted 10 products with Variation Converter. Would you leave a review on WordPress.org? It helps other store owners decide whether the plugin is right for them.',
		url: '#',
		onSeen: () => {},
		onClose: () => {},
	},
};
