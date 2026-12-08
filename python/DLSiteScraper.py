import asyncio
import argparse
import json
import logging
import os
import re
import sys
from enum import Enum
from pathlib import Path

from dlsite_async import DlsiteAPI
from dlsite_async.work import WorkOption, WorkType

from weekly_logging import WeeklyFileHandler

ADDITIONAL_PRODUCT_FORMAT_OPTIONS = {
    WorkOption.VOICE,
    WorkOption.MUSIC,
    WorkOption.VIDEO,
}

MIRRORED_PRODUCT_FORMAT_OPTIONS = {
    WorkOption.VOICE: WorkType.VOICE_ASMR,
    WorkOption.MUSIC: WorkType.MUSIC,
    WorkOption.VIDEO: WorkType.VIDEO,
}


def parse_arguments(argv=None):
    parser = argparse.ArgumentParser()
    parser.add_argument("--work-id", required=True)
    parser.add_argument("--json-output", required=True)
    parser.add_argument("--log-directory", required=True)
    parser.add_argument("--locale-config", required=True)
    return parser.parse_args(argv)


def configure_logging(log_directory):
    logging.basicConfig(
        handlers=[
            WeeklyFileHandler(
                Path(log_directory),
                "DLSiteScraper",
                retention_days=os.getenv("LOG_RETENTION_DAYS"),
            )
        ],
        level=logging.DEBUG,
        format="%(asctime)s \n%(message)s",
        datefmt="[%Y-%m-%d] [%H:%M:%S]",
        force=True,
    )


def to_serializable(obj):
    if isinstance(obj, WorkOption):
        return obj.value
    if isinstance(obj, Enum):
        return {
            "_value_": to_serializable(obj.value),
            "_name_": obj.name,
        }
    if isinstance(obj, dict):
        return {k: to_serializable(v) for k, v in obj.items()}
    elif isinstance(obj, list):
        return [to_serializable(i) for i in obj]
    elif hasattr(obj, "model_dump"):
        return to_serializable(obj.model_dump())
    elif hasattr(obj, "__dict__"):
        return to_serializable(vars(obj))
    elif isinstance(obj, (str, int, float, bool)) or obj is None:
        return obj
    else:
        return str(obj)  # Fallback for anything weird


def product_format_codes(work):
    formats = []
    work_type = getattr(work, "work_type", None)

    if isinstance(work_type, WorkType):
        formats.append(work_type.value)

    for option in getattr(work, "options", None) or []:
        if (
            option in ADDITIONAL_PRODUCT_FORMAT_OPTIONS
            and MIRRORED_PRODUCT_FORMAT_OPTIONS[option] != work_type
            and option.value not in formats
        ):
            formats.append(option.value)

    return formats


def parse_locale_config(raw_config):
    try:
        config = json.loads(raw_config)
    except json.JSONDecodeError as error:
        raise ValueError(f"Invalid locale config JSON: {error.msg}") from error

    if not isinstance(config, dict):
        raise ValueError("Locale config must be an object")

    canonical = config.get("canonical")
    locales = config.get("locales")

    if not isinstance(canonical, str):
        raise ValueError("Locale config canonical key must be a string")
    if not isinstance(locales, dict):
        raise ValueError("Locale config locales must be an object")
    if canonical not in locales:
        raise ValueError("Locale config canonical key must exist in locales")

    return canonical, locales


async def dlsite_for_locale(work_id, api_locale):
    if api_locale is None:
        async with DlsiteAPI() as api:
            return await api.get_work(work_id)

    async with DlsiteAPI(locale=api_locale) as api:
        return await api.get_work(work_id)


async def fetch_work_data(work_id, locales):
    works = {}

    # Fetch sequentially
    for output_locale, api_locale in locales.items():
        try:
            works[output_locale] = await dlsite_for_locale(work_id, api_locale)
        except Exception as error:
            raise RuntimeError(
                f"Failed to fetch locale {output_locale!r} using DLsite API locale {api_locale!r}: {error}"
            ) from error

    return works


def map_known_error(error_message: str, work_id: str):
    """
    Returns (user_message, exit_code) for known errors, else None.
    Keep user_message to ONE LINE so Laravel can display it cleanly.
    """
    msg = (error_message or "").strip()

    patterns = [
        (f"Failed to get product info for {work_id}", "dlsite.work.geo_blocked", 2),
        (f"Not Found", "dlsite.work.deleted_or_missing", 2),
        (f"Bad Request", "dlsite.work.missing", 2),
    ]

    for pattern, user_message, exit_code in patterns:
        if re.search(pattern, msg, flags=re.IGNORECASE):
            return user_message, exit_code

    return None


def run(arguments):
    canonical_locale, locale_config = parse_locale_config(arguments.locale_config)
    works = asyncio.run(fetch_work_data(arguments.work_id, locale_config))
    locales = {}

    for output_locale, work in works.items():
        serialized = to_serializable(work)
        serialized["product_format"] = product_format_codes(work)
        locales[output_locale] = serialized

    canonical = locales[canonical_locale]
    combined = {"locales": locales}
    json_output = Path(arguments.json_output)
    json_output.parent.mkdir(parents=True, exist_ok=True)

    with open(json_output, "w", encoding="utf-8") as f:
        json.dump(combined, f, ensure_ascii=False, indent=2)

    product_id = canonical.get("product_id") or arguments.work_id
    logging.info(f"{product_id} completed")

    return {
        "product_id": product_id,
        "json_path": str(json_output),
    }


def main(argv=None):
    arguments = parse_arguments(argv)
    configure_logging(arguments.log_directory)

    try:
        print(json.dumps(run(arguments), ensure_ascii=False))
        return 0
    except Exception as error:
        error_message = str(error).strip()
        logging.error(f"Error occurred:\n{error}")
        mapped = map_known_error(error_message, arguments.work_id)

        if mapped:
            user_message, exit_code = mapped
            print(user_message, file=sys.stderr)
            return exit_code

        print(error_message, file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main())
