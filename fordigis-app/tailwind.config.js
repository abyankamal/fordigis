import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.vue',
    ],

    theme: {
        extend: {
            fontFamily: {
                sans: ['"Plus Jakarta Sans"', ...defaultTheme.fontFamily.sans],
                mono: ['"JetBrains Mono"', ...defaultTheme.fontFamily.mono],
            },
            colors: {
                // Cool Civic Slate Neutral Ramp
                canvas: '#F4F7FB',
                surface: '#FFFFFF',
                raised: '#EBF1F8',
                hairline: '#D4E0EE',
                ink: {
                    DEFAULT: '#0F1E36',
                    secondary: '#334155',
                    muted: '#52637A',
                },
                // Primary Institutional Blue
                accent: {
                    DEFAULT: '#1D4ED8',
                    hover: '#1E3A8A',
                    soft: '#EFF6FF',
                    border: '#BFDBFE',
                },
                // Secondary Civic Orange Accent
                highlight: {
                    DEFAULT: '#EA580C',
                    strong: '#C2410C',
                    hover: '#9A3412',
                    soft: '#FFF7ED',
                    border: '#FED7AA',
                },
                // Institutional Navy Header & Auth Panel
                navy: {
                    DEFAULT: '#132F5C',
                    hover: '#163A70',
                },
                // Calibrated Semantic Colors
                semantic: {
                    success: {
                        DEFAULT: '#047857',
                        soft: '#ECFDF5',
                        border: '#A7F3D0',
                        hover: '#065F46',
                    },
                    warning: {
                        DEFAULT: '#EA580C',
                        strong: '#C2410C',
                        soft: '#FFF7ED',
                        border: '#FED7AA',
                    },
                    danger: {
                        DEFAULT: '#B91C1C',
                        soft: '#FEF2F2',
                        border: '#FECACA',
                        hover: '#991B1B',
                    },
                    info: {
                        DEFAULT: '#1D4ED8',
                        soft: '#EFF6FF',
                        border: '#BFDBFE',
                    },
                },
            },
            boxShadow: {
                subtle: '0 1px 2px rgba(0, 0, 0, 0.04)',
                floating: '0 8px 24px rgba(0, 0, 0, 0.06)',
            },
            transitionTimingFunction: {
                unslop: 'cubic-bezier(0.22, 1, 0.36, 1)',
            },
        },
    },

    plugins: [forms],
};
