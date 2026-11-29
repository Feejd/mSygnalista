// Konfiguracja Tailwinda. Po zmianie klas w PHP przebuduj CSS: npm run css
module.exports = {
    content: [
        './public/**/*.php',
        './includes/**/*.php',
        './public/assets/js/**/*.js',
    ],
    theme: {
        extend: {
            colors: {
                mobiRed: '#D32F2F',
                mobiRedDark: '#B71C1C',
                mobiBg: '#F3F4F6',
                mobiCard: '#FFFFFF',
                mobiTextMain: '#1F2937',
                mobiTextMuted: '#6B7280',
            },
        },
    },
    plugins: [],
};
