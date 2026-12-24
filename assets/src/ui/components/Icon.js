/**
 * ZestCart icon set.
 *
 * One outline family (Lucide, ISC licence) on a 24px grid, curated to the
 * names below. Use <Icon name="orders" /> — never import Lucide directly in
 * screens, so the set stays consistent and swappable.
 */
import {
	AlertTriangle,
	ArrowLeft,
	ArrowRight,
	Box,
	Check,
	ChevronDown,
	ChevronUp,
	ChevronLeft,
	ChevronRight,
	Command,
	CreditCard,
	Download,
	FileSpreadsheet,
	ExternalLink,
	Globe,
	Image,
	Info,
	LayoutDashboard,
	Loader2,
	Moon,
	MoreHorizontal,
	Package,
	Palette,
	Pencil,
	Percent,
	Plus,
	Puzzle,
	Receipt,
	Search,
	Settings,
	ShoppingBag,
	Sparkles,
	Store,
	Sun,
	Tag,
	Trash2,
	TrendingUp,
	Truck,
	Upload,
	Users,
	X,
} from 'lucide-react';

export const ICONS = {
	dashboard: LayoutDashboard,
	orders: ShoppingBag,
	products: Package,
	customers: Users,
	settings: Settings,
	store: Store,
	shipping: Truck,
	tax: Percent,
	payments: CreditCard,
	invoice: Receipt,
	coupon: Tag,
	market: Puzzle,
	appearance: Palette,
	globe: Globe,
	box: Box,
	sales: TrendingUp,
	plus: Plus,
	edit: Pencil,
	delete: Trash2,
	search: Search,
	command: Command,
	check: Check,
	close: X,
	info: Info,
	warning: AlertTriangle,
	more: MoreHorizontal,
	'chevron-right': ChevronRight,
	'chevron-down': ChevronDown,
	'chevron-up': ChevronUp,
	'chevron-left': ChevronLeft,
	image: Image,
	'arrow-right': ArrowRight,
	'arrow-left': ArrowLeft,
	external: ExternalLink,
	sparkles: Sparkles,
	spinner: Loader2,
	sun: Sun,
	moon: Moon,
	upload: Upload,
	download: Download,
	spreadsheet: FileSpreadsheet,
};

// Icons that point left or right are mirrored in right-to-left languages.
const DIRECTIONAL = new Set( [ 'arrow-left', 'arrow-right', 'chevron-left', 'chevron-right' ] );

export default function Icon( { name, size = 18, className = '', label, ...rest } ) {
	const Glyph = ICONS[ name ];
	if ( ! Glyph ) {
		return null;
	}
	return (
		<Glyph
			size={ size }
			strokeWidth={ 1.75 }
			className={ `zc-icon ${ DIRECTIONAL.has( name ) ? 'zc-icon--flip ' : '' }${ className }`.trim() }
			aria-hidden={ label ? undefined : true }
			aria-label={ label }
			role={ label ? 'img' : undefined }
			focusable="false"
			{ ...rest }
		/>
	);
}
