import View from "./View";

/** Static export: one placeholder page; the web server maps every key to it (see public/.htaccess). */
export function generateStaticParams() {
  return [{ key: "_" }];
}

export default function Page() {
  return <View />;
}
