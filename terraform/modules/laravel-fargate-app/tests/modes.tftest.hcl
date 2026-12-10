mock_provider "aws" {
  source = "./tests/mocks"
}

mock_provider "aws" {
  alias  = "us_west_2"
  source = "./tests/mocks"
}

variables {
  name            = "shop"
  domain_name     = "shop.example.com"
  route53_zone_id = "Z0123456789EXAMPLE"
}

run "defaults_to_minimal" {
  command = plan

  assert {
    condition     = output.infra_mode == "minimal"
    error_message = "infra_mode should default to minimal."
  }

  assert {
    condition = (
      output.sizes.web_cpu == 512 &&
      output.sizes.web_memory == 1024 &&
      output.sizes.web_min_tasks == 1 &&
      output.sizes.web_max_tasks == 2 &&
      output.sizes.ops_memory == 2048 &&
      output.sizes.aurora_max_acu == 4 &&
      output.sizes.aurora_reader == false
    )
    error_message = "minimal sizes are not resolved from the shipped modes file."
  }
}

run "resolves_max" {
  command = plan

  variables {
    infra_mode = "max"
  }

  assert {
    condition = (
      output.sizes.web_cpu == 4096 &&
      output.sizes.web_max_tasks == 40 &&
      output.sizes.aurora_max_acu == 256 &&
      output.sizes.aurora_reader == true &&
      output.sizes.redis_replicas == 1
    )
    error_message = "max sizes are not resolved from the shipped modes file."
  }
}

run "override_wins_over_mode" {
  command = plan

  variables {
    infra_mode = "normal"
    web_cpu    = 2048
    web_memory = 4096
  }

  assert {
    condition     = output.sizes.web_cpu == 2048 && output.sizes.web_memory == 4096
    error_message = "Override variables must win over the mode."
  }

  assert {
    condition     = output.sizes.web_min_tasks == 1 && output.sizes.aurora_max_acu == 8
    error_message = "Values without an override must still come from the mode."
  }
}

run "reads_a_custom_modes_file" {
  command = plan

  variables {
    infra_modes_file = "tests/fixtures/infra-modes.json"
    infra_mode       = "tiny"
  }

  assert {
    condition     = output.infra_mode == "tiny" && output.sizes.web_cpu == 256 && output.sizes.web_memory == 512
    error_message = "A root's own modes file must replace the shipped one."
  }
}

run "reads_a_custom_modes_file_without_its_comment_key" {
  command = plan

  variables {
    infra_modes_file = "tests/fixtures/infra-modes.json"
    infra_mode       = "_comment"
  }

  expect_failures = [var.infra_mode]
}

run "rejects_an_unknown_mode" {
  command = plan

  variables {
    infra_mode = "huge"
  }

  expect_failures = [var.infra_mode]
}

run "rejects_a_mode_from_another_file" {
  command = plan

  variables {
    infra_modes_file = "tests/fixtures/infra-modes.json"
    infra_mode       = "minimal"
  }

  expect_failures = [var.infra_mode]
}

run "rejects_bad_names_shop_upper" {
  command = plan

  variables {
    name = "Shop"
  }

  expect_failures = [var.name]
}

run "rejects_bad_names_shop_underscore" {
  command = plan

  variables {
    name = "shop_1"
  }

  expect_failures = [var.name]
}

run "rejects_bad_names_leading_digit" {
  command = plan

  variables {
    name = "1shop"
  }

  expect_failures = [var.name]
}

run "rejects_bad_names_trailing_hyphen" {
  command = plan

  variables {
    name = "shop-"
  }

  expect_failures = [var.name]
}

run "rejects_bad_names_double_hyphen" {
  command = plan

  variables {
    name = "shop--x"
  }

  expect_failures = [var.name]
}

run "rejects_bad_names_one_character" {
  command = plan

  variables {
    name = "a"
  }

  expect_failures = [var.name]
}

run "rejects_bad_names_twenty_one_characters" {
  command = plan

  variables {
    name = "abcdefghijklmnopqrstu"
  }

  expect_failures = [var.name]
}

run "accepts_a_twenty_character_name" {
  command = plan

  variables {
    name = "abcdefghij-klmnopqrs"
  }

  assert {
    condition     = output.infra_mode == "minimal"
    error_message = "A 20-character name must plan."
  }
}

run "rejects_min_above_max" {
  command = plan

  variables {
    web_min_tasks = 5
    web_max_tasks = 2
  }

  expect_failures = [output.sizes, aws_appautoscaling_target.web]
}

run "rejects_min_acu_above_max" {
  command = plan

  variables {
    aurora_min_acu = 16
  }

  expect_failures = [output.sizes]
}

run "rejects_no_certificate_source" {
  command = plan

  variables {
    route53_zone_id = null
    certificate_arn = null
  }

  expect_failures = [var.certificate_arn]
}

run "accepts_an_existing_certificate" {
  command = plan

  variables {
    route53_zone_id = null
    certificate_arn = "arn:aws:acm:eu-west-1:123456789012:certificate/abc"
  }

  assert {
    condition     = output.infra_mode == "minimal"
    error_message = "An existing certificate without a zone must plan."
  }
}
