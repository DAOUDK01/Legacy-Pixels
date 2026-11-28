import View from "./View";

/** Static export: one placeholder page; the web server maps every id to it (see public/.htaccess). */
export function generateStaticParams() {
  return [{ id: "_" }];
}

export default function Page() {
  return <View />;
}
