/**
 * The Kaduna State Primary Health Care Board logo, in a white disc on the rail green: the brand
 * mark of the public header, the admin rail and the sign-in page. Decorative: the app's name is
 * always written beside it.
 */
export default function BrandSeal({ size = 'md' }: { size?: 'md' | 'lg' }) {
    return (
        <span
            aria-hidden="true"
            className={`grid shrink-0 place-items-center overflow-hidden rounded-full bg-white ring-1 ring-rail-accent/70 ring-offset-2 ring-offset-rail ${size === 'lg' ? 'size-12' : 'size-11'}`}
        >
            <img src="/images/kdphcb-logo.png" alt="" width={256} height={256} className="size-full object-contain" />
        </span>
    );
}
