import type { SVGAttributes } from 'react';

export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            {...props}
            viewBox="0 0 512 512"
            xmlns="http://www.w3.org/2000/svg"
        >
            <defs>
                <linearGradient
                    id="tb-icon-grad-main"
                    x1="87.68"
                    y1="252.97"
                    x2="494.68"
                    y2="252.97"
                    gradientUnits="userSpaceOnUse"
                >
                    <stop offset="0" stopColor="#3ca58b" />
                    <stop offset="1" stopColor="#2a9bd7" />
                </linearGradient>
                <linearGradient
                    id="tb-icon-grad-1"
                    x1="223.13"
                    y1="284.37"
                    x2="276.04"
                    y2="123.88"
                    gradientUnits="userSpaceOnUse"
                >
                    <stop offset="0" stopColor="#3ca58b" />
                    <stop offset=".78" stopColor="#35a4a3" />
                </linearGradient>
                <linearGradient
                    id="tb-icon-grad-2"
                    x1="307"
                    y1="297.05"
                    x2="366"
                    y2="145.32"
                    gradientUnits="userSpaceOnUse"
                >
                    <stop offset="0" stopColor="#37a59c" />
                    <stop offset="1" stopColor="#2f9ebf" />
                </linearGradient>
                <linearGradient
                    id="tb-icon-grad-3"
                    x1="416.79"
                    y1="285.27"
                    x2="474.83"
                    y2="135.36"
                    gradientUnits="userSpaceOnUse"
                >
                    <stop offset="0" stopColor="#33a1b1" />
                    <stop offset="1" stopColor="#2a9bd5" />
                </linearGradient>
                <linearGradient
                    id="tb-icon-grad-4"
                    x1="123.56"
                    y1="277.16"
                    x2="525.29"
                    y2="277.16"
                    gradientUnits="userSpaceOnUse"
                >
                    <stop offset="0" stopColor="#3ca58b" />
                    <stop offset="1" stopColor="#2a9bd7" />
                </linearGradient>
            </defs>
            <g transform="translate(-23.75 29.15) scale(0.97235)">
                <path
                    fill="#3ca591"
                    d="M132.62,306.04c-18.33,0-33.2,14.86-33.2,33.2s14.86,33.2,33.2,33.2,33.2-14.86,33.2-33.2-14.86-33.2-33.2-33.2ZM132.62,355.43c-8.94,0-16.19-7.25-16.19-16.19s7.25-16.19,16.19-16.19,16.19,7.25,16.19,16.19-7.25,16.19-16.19,16.19Z"
                />
                <polygon
                    fill="#1d715d"
                    points="243.04 307.23 184.13 307.23 152.66 166.41 211.56 162.46 243.04 307.23"
                />
                <path
                    fill="#2fa1b0"
                    d="M407.09,306.04c-18.33,0-33.2,14.86-33.2,33.2s14.86,33.2,33.2,33.2,33.2-14.86,33.2-33.2-14.86-33.2-33.2-33.2ZM407.09,355.43c-8.94,0-16.19-7.25-16.19-16.19s7.25-16.19,16.19-16.19,16.19,7.25,16.19,16.19-7.25,16.19-16.19,16.19Z"
                />
                <polygon
                    fill="#1d715d"
                    points="333.31 306.04 274.41 306.04 238.58 160.64 297.48 154.26 333.31 306.04"
                />
                <path
                    fill="url(#tb-icon-grad-main)"
                    d="M183.63,306.04h-9.72l-2.24-7.13,39.89-136.45-45.88,3.07-58.59,2.07s-21.43-2.24-31.96,17.2c-10.53,19.43-25.1,69.63-25.1,69.63v36.03l2.43,6.88v6.48l-6.88,2.23v33.2l8.5,4.25h36.84s2.02-43.32,32.79-44.94c0,0,23.88-3.24,33.2,7.49,0,0,16.6,11.13,15.79,37.45h192.29s1.62-28.34,16.6-37.45h-197.96ZM60.56,322.06h-10.63v-13.66h10.63c1.38,4.45,1.38,9.21,0,13.66ZM135,235.71s-.71,6.38-2.83,6.98l-56.12,16.7s-15.79,5.77-13.06-9.11l16.4-48.58s3.95-11.23,11.54-12.14h44.08v46.15Z"
                />
                <polygon
                    fill="url(#tb-icon-grad-1)"
                    points="297.48 154.26 238.58 160.64 184.13 307.23 243.04 307.23 297.48 154.26"
                />
                <path
                    fill="#1d715d"
                    d="M445.45,306.04l-32.91-1.71c-5.36-.28-10.73-.17-16.07.33l-14.88,1.38-46.25-158.53,58.9-5.26,51.21,163.79Z"
                />
                <polygon
                    fill="url(#tb-icon-grad-2)"
                    points="394.24 142.25 335.33 147.52 274.41 306.04 333.31 306.04 394.24 142.25"
                />
                <path
                    fill="url(#tb-icon-grad-3)"
                    d="M530.42,182l-41.52-87.84-87.84,41.52,35.97,12.88-55.44,157.49,9.42-1.17c7.72-.96,15.52-1.21,23.28-.73l31.16,1.91,48.3-137.18,36.68,13.13Z"
                />
                <path
                    fill="url(#tb-icon-grad-4)"
                    d="M445.45,346.59s4.94-28.46-15.71-40.54h35.22l35.22-101.15,26.85,11.74v132.78l-25.23-23.48h-49.79s2.43,17.41.81,21.86l-7.37-1.21Z"
                />
            </g>
        </svg>
    );
}
